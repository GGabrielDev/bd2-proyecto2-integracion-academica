<?php

declare(strict_types=1);

use App\Application\Adapters\ExtAdmisionAdapter;
use App\Application\Adapters\ExtBienestarAdapter;
use App\Application\Adapters\ExtLmsJsonAdapter;
use App\Application\Adapters\ExtLmsXmlAdapter;
use App\Application\Adapters\ExtRegistroAdapter;
use App\Application\DomainRules\UnegGradeConverter;
use App\Application\Transformers\CsvFormulaSafeExporter;
use App\Application\Transformers\JsonXmlActaTransformer;
use App\Application\Transformers\KardexHtmlRenderer;
use App\Application\UseCases\ArchiveReportUseCase;
use App\Application\UseCases\ExportActaUseCase;
use App\Application\UseCases\ImportActaXmlUseCase;
use App\Application\UseCases\ProcessWebhookUseCase;
use App\Application\UseCases\SyncAllSourcesUseCase;
use App\Application\UseCases\SyncSourceUseCase;
use App\Domain\Contract\ArchiveStorageInterface;
use App\Domain\Contract\SourceHttpClientInterface;
use App\Domain\Policy\SourceOfTruthPolicy;
use App\Http\Controllers\AcademicController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\IngestionController;
use App\Http\Controllers\ReportController;
use App\Http\Middleware\AuthMiddleware;
use App\Http\Middleware\LoginRateLimitMiddleware;
use App\Http\Middleware\RbacMiddleware;
use App\Http\Security\FileLoginRateLimiter;
use App\Http\Security\LoginRateLimiterInterface;
use App\Http\Security\PasswordHasher;
use App\Http\Security\Role;
use App\Http\Security\SessionCookieManager;
use App\Infrastructure\Http\HttpSourceClient;
use App\Infrastructure\Persistence\PdoAcademicQueryRepository;
use App\Infrastructure\Persistence\PdoAdminRepository;
use App\Infrastructure\Persistence\PdoIngestionRepository;
use App\Infrastructure\Storage\ArchiveContentGuard;
use App\Infrastructure\Storage\ArchiveStorageFactory;
use App\Infrastructure\Storage\EnvSecretResolver;
use App\Infrastructure\Validation\OpisJsonSchemaValidator;
use App\Infrastructure\Xml\HardenedXmlParser;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

$readEnv = static function (string $key, string $default): string {
    if (array_key_exists($key, $_ENV) && (string) $_ENV[$key] !== '') {
        return (string) $_ENV[$key];
    }
    $val = getenv($key);

    return ($val !== false && $val !== '') ? $val : $default;
};

$makeAuthRbacGuard = static function (ContainerInterface $container, Role ...$roles): MiddlewareInterface {
    /** @var AuthMiddleware $auth */
    $auth = $container->get(AuthMiddleware::class);
    $rbac = new RbacMiddleware(...$roles);

    return new class($auth, $rbac) implements MiddlewareInterface {
        public function __construct(
            private readonly AuthMiddleware $auth,
            private readonly RbacMiddleware $rbac,
        ) {
        }

        public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
        {
            $rbac = $this->rbac;

            return $this->auth->process(
                $request,
                new class($rbac, $handler) implements RequestHandlerInterface {
                    public function __construct(
                        private readonly RbacMiddleware $rbac,
                        private readonly RequestHandlerInterface $next,
                    ) {
                    }

                    public function handle(ServerRequestInterface $request): ResponseInterface
                    {
                        return $this->rbac->process($request, $this->next);
                    }
                }
            );
        }
    };
};

$definitions = [
    PasswordHasher::class => static fn (): PasswordHasher => new PasswordHasher(),

    SessionCookieManager::class => static function () use ($readEnv): SessionCookieManager {
        $secret = $readEnv('SESSION_SECRET', '');
        if ($secret === '') {
            $secret = bin2hex(random_bytes(32));
        } elseif (strlen($secret) < 16) {
            throw new RuntimeException('La variable de entorno SESSION_SECRET debe tener al menos 16 caracteres.');
        }
        $cookieName = $readEnv('SESSION_COOKIE_NAME', SessionCookieManager::DEFAULT_COOKIE_NAME);
        $secureRaw = $readEnv('SESSION_COOKIE_SECURE', 'true');
        $secureCookie = filter_var($secureRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;

        return new SessionCookieManager($secret, $cookieName, SessionCookieManager::DEFAULT_TTL_SECONDS, null, $secureCookie);
    },

    LoginRateLimiterInterface::class => static function () use ($readEnv): LoginRateLimiterInterface {
        $max = max(1, (int) $readEnv('AUTH_MAX_LOGIN_ATTEMPTS', '5'));
        $lockout = max(1, (int) $readEnv('AUTH_LOCKOUT_SECONDS', '300'));
        $storageDir = $readEnv('RATE_LIMIT_STORAGE_DIR', sys_get_temp_dir() . '/uneg_login_ratelimit');

        return new FileLoginRateLimiter($storageDir, $max, $lockout);
    },

    AuthMiddleware::class => static fn (ContainerInterface $c): AuthMiddleware => new AuthMiddleware(
        $c->get(SessionCookieManager::class)
    ),

    LoginRateLimitMiddleware::class => static function (ContainerInterface $c) use ($readEnv): LoginRateLimitMiddleware {
        $trustedRaw = $readEnv('TRUSTED_PROXIES', '');
        $trustedProxies = $trustedRaw === ''
            ? []
            : array_values(array_filter(array_map('trim', explode(',', $trustedRaw)), static fn (string $v): bool => $v !== ''));

        return new LoginRateLimitMiddleware(
            $c->get(LoginRateLimiterInterface::class),
            $c->get(ResponseFactoryInterface::class),
            $trustedProxies
        );
    },

    'guard.rbac.consulta' => static fn (ContainerInterface $c): MiddlewareInterface => $makeAuthRbacGuard(
        $c,
        Role::CONSULTA,
        Role::OPERADOR_INTEGRACION,
        Role::ADMIN
    ),

    'guard.rbac.operador_integracion' => static fn (ContainerInterface $c): MiddlewareInterface => $makeAuthRbacGuard(
        $c,
        Role::OPERADOR_INTEGRACION,
        Role::ADMIN
    ),

    'guard.rbac.admin' => static fn (ContainerInterface $c): MiddlewareInterface => $makeAuthRbacGuard(
        $c,
        Role::ADMIN
    ),

    OpisJsonSchemaValidator::class => static fn (): OpisJsonSchemaValidator => new OpisJsonSchemaValidator(),
    HardenedXmlParser::class => static fn (): HardenedXmlParser => new HardenedXmlParser(),
    UnegGradeConverter::class => static fn (): UnegGradeConverter => new UnegGradeConverter(),
    CsvFormulaSafeExporter::class => static fn (): CsvFormulaSafeExporter => new CsvFormulaSafeExporter(),
    KardexHtmlRenderer::class => static fn (): KardexHtmlRenderer => new KardexHtmlRenderer(),

    JsonXmlActaTransformer::class => static fn (ContainerInterface $c): JsonXmlActaTransformer => new JsonXmlActaTransformer(
        $c->get(HardenedXmlParser::class)
    ),

    ArchiveStorageFactory::class => static fn (): ArchiveStorageFactory => new ArchiveStorageFactory(
        new EnvSecretResolver(),
        new ArchiveContentGuard()
    ),

    SourceHttpClientInterface::class => static function (ContainerInterface $c): SourceHttpClientInterface {
        /** @var array{external_api_base_url?: string} $settings */
        $settings = $c->get('settings');

        return new HttpSourceClient(
            baseUrl: (string) ($settings['external_api_base_url'] ?? 'http://localhost')
        );
    },

    PdoIngestionRepository::class => static fn (ContainerInterface $c): PdoIngestionRepository => new PdoIngestionRepository(
        $c->get(PDO::class),
        $c->get(SourceOfTruthPolicy::class)
    ),

    PdoAcademicQueryRepository::class => static fn (ContainerInterface $c): PdoAcademicQueryRepository => new PdoAcademicQueryRepository(
        $c->get(PDO::class)
    ),

    PdoAdminRepository::class => static fn (ContainerInterface $c): PdoAdminRepository => new PdoAdminRepository(
        $c->get(PDO::class)
    ),

    ExtAdmisionAdapter::class => static fn (ContainerInterface $c): ExtAdmisionAdapter => new ExtAdmisionAdapter(
        $c->get(OpisJsonSchemaValidator::class),
        $c->get(LoggerInterface::class)
    ),

    ExtBienestarAdapter::class => static fn (ContainerInterface $c): ExtBienestarAdapter => new ExtBienestarAdapter(
        $c->get(LoggerInterface::class)
    ),

    ExtRegistroAdapter::class => static fn (ContainerInterface $c): ExtRegistroAdapter => new ExtRegistroAdapter(
        $c->get(LoggerInterface::class)
    ),

    ExtLmsJsonAdapter::class => static fn (ContainerInterface $c): ExtLmsJsonAdapter => new ExtLmsJsonAdapter(
        $c->get(OpisJsonSchemaValidator::class),
        $c->get(LoggerInterface::class),
        $c->get(UnegGradeConverter::class)
    ),

    ExtLmsXmlAdapter::class => static fn (ContainerInterface $c): ExtLmsXmlAdapter => new ExtLmsXmlAdapter(
        $c->get(OpisJsonSchemaValidator::class),
        $c->get(LoggerInterface::class),
        $c->get(UnegGradeConverter::class),
        $c->get(HardenedXmlParser::class)
    ),

    SyncSourceUseCase::class => static function (ContainerInterface $c): SyncSourceUseCase {
        /** @var array{external_api_base_url?: string} $settings */
        $settings = $c->get('settings');
        $storageOverride = $c->has(ArchiveStorageInterface::class) ? $c->get(ArchiveStorageInterface::class) : null;

        return new SyncSourceUseCase(
            ingestionRepo: $c->get(PdoIngestionRepository::class),
            adminRepo: $c->get(PdoAdminRepository::class),
            httpClient: $c->get(SourceHttpClientInterface::class),
            admisionAdapter: $c->get(ExtAdmisionAdapter::class),
            bienestarAdapter: $c->get(ExtBienestarAdapter::class),
            registroAdapter: $c->get(ExtRegistroAdapter::class),
            lmsJsonAdapter: $c->get(ExtLmsJsonAdapter::class),
            lmsXmlAdapter: $c->get(ExtLmsXmlAdapter::class),
            storageFactory: $c->get(ArchiveStorageFactory::class),
            logger: $c->get(LoggerInterface::class),
            externalApiBaseUrl: (string) ($settings['external_api_base_url'] ?? 'http://localhost'),
            storageOverride: $storageOverride,
        );
    },

    SyncAllSourcesUseCase::class => static fn (ContainerInterface $c): SyncAllSourcesUseCase => new SyncAllSourcesUseCase(
        $c->get(SyncSourceUseCase::class),
        $c->get(SourceOfTruthPolicy::class)
    ),

    ProcessWebhookUseCase::class => static fn (ContainerInterface $c): ProcessWebhookUseCase => new ProcessWebhookUseCase(
        $c->get(PdoIngestionRepository::class),
        $c->get(ExtAdmisionAdapter::class),
        $c->get(ExtBienestarAdapter::class),
        $c->get(ExtRegistroAdapter::class),
        $c->get(ExtLmsJsonAdapter::class),
        $c->get(LoggerInterface::class)
    ),

    ImportActaXmlUseCase::class => static fn (ContainerInterface $c): ImportActaXmlUseCase => new ImportActaXmlUseCase(
        $c->get(PdoIngestionRepository::class),
        $c->get(HardenedXmlParser::class),
        $c->get(ExtLmsXmlAdapter::class),
        $c->get(JsonXmlActaTransformer::class),
        $c->get(OpisJsonSchemaValidator::class),
        $c->get(LoggerInterface::class)
    ),

    ExportActaUseCase::class => static fn (ContainerInterface $c): ExportActaUseCase => new ExportActaUseCase(
        $c->get(PdoAcademicQueryRepository::class),
        $c->get(JsonXmlActaTransformer::class),
        $c->get(CsvFormulaSafeExporter::class)
    ),

    ArchiveReportUseCase::class => static function (ContainerInterface $c): ArchiveReportUseCase {
        $storageOverride = $c->has(ArchiveStorageInterface::class) ? $c->get(ArchiveStorageInterface::class) : null;

        return new ArchiveReportUseCase(
            queryRepo: $c->get(PdoAcademicQueryRepository::class),
            adminRepo: $c->get(PdoAdminRepository::class),
            exportActaUseCase: $c->get(ExportActaUseCase::class),
            kardexHtmlRenderer: $c->get(KardexHtmlRenderer::class),
            csvExporter: $c->get(CsvFormulaSafeExporter::class),
            schemaValidator: $c->get(OpisJsonSchemaValidator::class),
            storageFactory: $c->get(ArchiveStorageFactory::class),
            storageOverride: $storageOverride,
        );
    },

    AuthController::class => static fn (ContainerInterface $c): AuthController => new AuthController(
        $c->get(PdoAdminRepository::class),
        $c->get(PasswordHasher::class),
        $c->get(SessionCookieManager::class)
    ),

    AcademicController::class => static fn (ContainerInterface $c): AcademicController => new AcademicController(
        $c->get(PdoAcademicQueryRepository::class),
        $c->get(ArchiveReportUseCase::class),
        $c->get(ExportActaUseCase::class),
        $c->get(KardexHtmlRenderer::class)
    ),

    IngestionController::class => static fn (ContainerInterface $c): IngestionController => new IngestionController(
        $c->get(SyncSourceUseCase::class),
        $c->get(SyncAllSourcesUseCase::class),
        $c->get(ProcessWebhookUseCase::class),
        $c->get(ImportActaXmlUseCase::class),
        $c->get(PdoAcademicQueryRepository::class)
    ),

    ReportController::class => static fn (ContainerInterface $c): ReportController => new ReportController(
        $c->get(ArchiveReportUseCase::class),
        $c->get(PdoAdminRepository::class)
    ),

    AdminController::class => static fn (ContainerInterface $c): AdminController => new AdminController(
        $c->get(PdoAdminRepository::class),
        $c->get(PasswordHasher::class)
    ),
];

// Registra el driver de acervo activo cuando ARCHIVE_DEFAULT_DRIVER o ARCHIVE_LOCAL_BASE_PATH están configurados.
if ($readEnv('ARCHIVE_DEFAULT_DRIVER', '') !== '' || $readEnv('ARCHIVE_LOCAL_BASE_PATH', '') !== '') {
    $definitions[ArchiveStorageInterface::class] = static fn (ContainerInterface $c): ArchiveStorageInterface => $c
        ->get(ArchiveStorageFactory::class)
        ->createDefault();
}

return $definitions;
