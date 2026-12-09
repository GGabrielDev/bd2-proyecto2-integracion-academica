import { apiRequest } from './client';
import type {
  AuthSessionResponse,
  LoginRequest,
  LogoutResponse,
} from './types';

export async function loginRequest(payload: LoginRequest): Promise<AuthSessionResponse> {
  return apiRequest<AuthSessionResponse>('/api/v1/auth/login', {
    method: 'POST',
    body: payload,
  });
}

export async function logoutRequest(): Promise<LogoutResponse> {
  return apiRequest<LogoutResponse>('/api/v1/auth/logout', {
    method: 'POST',
  });
}

export async function fetchCurrentUser(signal?: AbortSignal): Promise<AuthSessionResponse> {
  return apiRequest<AuthSessionResponse>('/api/v1/auth/me', {
    signal,
  });
}
