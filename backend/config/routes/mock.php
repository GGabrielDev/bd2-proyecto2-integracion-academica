<?php

declare(strict_types=1);

use App\MockSources\ExtAdmisionProvider;
use App\MockSources\ExtBienestarProvider;
use App\MockSources\ExtLmsProvider;
use App\MockSources\ExtRegistroProvider;
use App\MockSources\MockConfigStore;
use App\MockSources\MockHttpResponder;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\App;

/**
 * Route module for heterogeneous external source simulator endpoints (/mock/*)
 * and live attribute-change simulation toggle (/api/v1/mock/config).
 */
return static function (App $app): void {
    $container = $app->getContainer();

    $resolveConfigStore = static function () use ($container): MockConfigStore {
        return ($container !== null && $container->has(MockConfigStore::class))
            ? $container->get(MockConfigStore::class)
            : new MockConfigStore();
    };

    $app->get('/mock/ext-admision/v1/applicants', function (Request $request, Response $response) use ($resolveConfigStore): Response {
        $state = $resolveConfigStore()->getState();
        $includeBroken = MockHttpResponder::resolveFlag($request, 'incluir_rotos', $state['incluir_rotos']);

        return MockHttpResponder::json(
            $response,
            (new ExtAdmisionProvider())->getApplicants($includeBroken)
        );
    });

    $app->get('/mock/ext-bienestar/v1/grants', function (Request $request, Response $response) use ($resolveConfigStore): Response {
        $state = $resolveConfigStore()->getState();
        $includeBroken = MockHttpResponder::resolveFlag($request, 'incluir_rotos', $state['incluir_rotos']);

        return MockHttpResponder::json(
            $response,
            (new ExtBienestarProvider())->getGrants($includeBroken)
        );
    });

    $app->get('/mock/ext-registro/v1/terms', function (Request $request, Response $response): Response {
        return MockHttpResponder::json(
            $response,
            (new ExtRegistroProvider())->getTerms()
        );
    });

    $app->get('/mock/ext-registro/v1/courses', function (Request $request, Response $response): Response {
        return MockHttpResponder::json(
            $response,
            (new ExtRegistroProvider())->getCourses()
        );
    });

    $app->get('/mock/ext-registro/v1/enrollments', function (Request $request, Response $response) use ($resolveConfigStore): Response {
        $state = $resolveConfigStore()->getState();
        $includeBroken = MockHttpResponder::resolveFlag($request, 'incluir_rotos', $state['incluir_rotos']);

        return MockHttpResponder::json(
            $response,
            (new ExtRegistroProvider())->getEnrollments($includeBroken)
        );
    });

    $app->get('/mock/ext-lms/v1/grades', function (Request $request, Response $response) use ($resolveConfigStore): Response {
        $state = $resolveConfigStore()->getState();
        $simulateChange = MockHttpResponder::resolveFlag(
            $request,
            'simular_cambio_atributo',
            $state['simular_cambio_atributo']
        );
        $includeBroken = MockHttpResponder::resolveFlag($request, 'incluir_rotos', $state['incluir_rotos']);

        return MockHttpResponder::json(
            $response,
            (new ExtLmsProvider())->getGradesV1($simulateChange, $includeBroken)
        );
    });

    $app->get('/mock/ext-lms/v2/grades', function (Request $request, Response $response) use ($resolveConfigStore): Response {
        $state = $resolveConfigStore()->getState();
        $simulateChange = MockHttpResponder::resolveFlag(
            $request,
            'simular_cambio_atributo',
            $state['simular_cambio_atributo']
        );
        $includeBroken = MockHttpResponder::resolveFlag($request, 'incluir_rotos', $state['incluir_rotos']);

        return MockHttpResponder::json(
            $response,
            (new ExtLmsProvider())->getGradesV2($simulateChange, $includeBroken)
        );
    });

    $app->get('/mock/ext-lms/v2/actas.xml', function (Request $request, Response $response) use ($resolveConfigStore): Response {
        $state = $resolveConfigStore()->getState();
        $simulateChange = MockHttpResponder::resolveFlag(
            $request,
            'simular_cambio_atributo',
            $state['simular_cambio_atributo']
        );
        $includeBroken = MockHttpResponder::resolveFlag($request, 'incluir_rotos', $state['incluir_rotos']);

        return MockHttpResponder::xml(
            $response,
            (new ExtLmsProvider())->getActasXml($simulateChange, $includeBroken)
        );
    });

    $configRoute = $app->post('/api/v1/mock/config', function (Request $request, Response $response) use ($resolveConfigStore): Response {
        $configStore = $resolveConfigStore();

        try {
            $body = MockHttpResponder::parseJsonObjectBody($request);
            $updated = $configStore->update($body);

            return MockHttpResponder::json($response, $updated, 200);
        } catch (InvalidArgumentException $exception) {
            $status = $exception->getCode() === 400 ? 400 : 422;

            return MockHttpResponder::errorJson(
                $response,
                $status,
                $exception->getMessage(),
                ['endpoint' => '/api/v1/mock/config']
            );
        }
    });

    // RBAC readiness hook (Issue #9/#12): cuando el middleware RBAC ('operador_integracion' o 'admin')
    // se registre en el contenedor DI bajo 'middleware.rbac.operador_integracion', protegerá esta ruta.
    if ($container !== null && $container->has('middleware.rbac.operador_integracion')) {
        $configRoute->add($container->get('middleware.rbac.operador_integracion'));
    }
};
