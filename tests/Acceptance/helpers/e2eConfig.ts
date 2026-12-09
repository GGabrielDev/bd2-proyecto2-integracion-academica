import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { expect, type APIRequestContext, type Page } from '@playwright/test';

export type E2ERole = 'consulta' | 'operador' | 'admin';

export interface RoleCredentials {
  readonly email: string;
  readonly password: string;
}

const currentDir = path.dirname(fileURLToPath(import.meta.url));
const fixturesDir = path.resolve(currentDir, '../../Fixtures');

export function loadFixtureText(relativePath: string): string {
  const fullPath = path.join(fixturesDir, relativePath);
  return fs.readFileSync(fullPath, 'utf-8');
}

export function loadFixtureJson<T = Record<string, unknown>>(relativePath: string): T {
  return JSON.parse(loadFixtureText(relativePath)) as T;
}

/**
 * Reads credentials strictly from environment variables (zero hardcoded secrets).
 */
export function getCredentials(role: E2ERole): RoleCredentials {
  const envMap: Record<E2ERole, { emailVar: string; passVar: string; defaultEmail: string }> = {
    consulta: {
      emailVar: 'E2E_CONSULTA_EMAIL',
      passVar: 'E2E_CONSULTA_PASSWORD',
      defaultEmail: 'consulta@uneg.local',
    },
    operador: {
      emailVar: 'E2E_OPERADOR_EMAIL',
      passVar: 'E2E_OPERADOR_PASSWORD',
      defaultEmail: 'operador@uneg.local',
    },
    admin: {
      emailVar: 'E2E_ADMIN_EMAIL',
      passVar: 'E2E_ADMIN_PASSWORD',
      defaultEmail: 'admin@uneg.local',
    },
  };

  const cfg = envMap[role];
  const email = (process.env[cfg.emailVar] ?? cfg.defaultEmail).trim();
  const password = (process.env[cfg.passVar] ?? '').trim();

  if (password === '') {
    throw new Error(
      `Falta la variable de entorno ${cfg.passVar} para ejecutar escenarios E2E del rol "${role}".`,
    );
  }

  return { email, password };
}

export async function loginViaUi(page: Page, role: E2ERole): Promise<void> {
  const { email, password } = getCredentials(role);

  await page.goto('/');
  const salirBtn = page.getByRole('button', { name: 'Salir', exact: true });
  if (await salirBtn.isVisible()) {
    await salirBtn.click();
    await expect(page.getByRole('button', { name: /Iniciar sesión/ })).toBeVisible();
  }

  await page.getByRole('button', { name: /Iniciar sesión/ }).click();
  await page.getByLabel('Correo institucional').fill(email);
  await page.getByLabel('Contraseña').fill(password);
  await page.getByRole('button', { name: 'Iniciar sesión' }).click();

  await expect(page.getByRole('button', { name: 'Salir', exact: true })).toBeVisible();
}

export async function logoutViaUi(page: Page): Promise<void> {
  const salirBtn = page.getByRole('button', { name: 'Salir', exact: true });
  if (await salirBtn.isVisible()) {
    await salirBtn.click();
    await expect(page.getByRole('button', { name: 'Iniciar sesión' })).toBeVisible();
  }
}

export async function loginViaApi(
  request: APIRequestContext,
  role: E2ERole,
): Promise<string> {
  const { email, password } = getCredentials(role);
  const res = await request.post('/api/v1/auth/login', {
    data: { email, password },
  });
  expect(res.status(), `Login API fallo para ${email}`).toBe(200);

  const setCookie = res.headers()['set-cookie'] ?? '';
  const match = /([^=\s;]+)=([^;]+)/.exec(setCookie);
  expect(match, 'Debe retornar cookie de sesion Set-Cookie').not.toBeNull();

  return `${match![1]}=${match![2]}`;
}
