export const DEFAULT_API_URL = 'http://localhost:8000';

export type BootstrapData = {
  enabled: boolean;
  min_app_version: string;
  consents: {
    version: string;
    required_documents: string[];
  };
  email_verification_required: boolean;
  password_min_length: number;
  plans: {
    free: {
      tier: string;
      label: string;
      tank_limit: number | null;
      plan_limit: number | null;
      supplies_limit: number | null;
    };
    pro: {
      tier: string;
      label: string;
      tank_limit: number | null;
      plan_limit: number | null;
      supplies_limit: number | null;
      price_grosze: number;
      currency: string;
      period: string | null;
    };
  };
};

export type MobileDevice = {
  id: number;
  name: string;
  created_at: string | null;
  last_used_at: string | null;
  is_current: boolean;
};

export type UserProfile = {
  id: number;
  name: string;
  email: string;
  city: string | null;
  tier: string;
  plan: string;
  fishroom_ends_at: string | null;
  email_verified_at: string | null;
  consents_current: boolean;
  permissions?: Record<string, boolean>;
};

export type LoginPayload = {
  email: string;
  password: string;
  device_name: string;
};

export type LoginResponse = {
  token: string;
  token_type: string;
  device: MobileDevice;
  user: UserProfile;
};

export type RegisterPayload = {
  name: string;
  email: string;
  password: string;
  password_confirmation: string;
  terms: boolean;
  privacy: boolean;
  adult: boolean;
  newsletter: boolean;
};

export type RegisterResponse = {
  status: 'verification_required' | 'registered';
  message: string;
};

export type ConsentsPayload = {
  terms: boolean;
  privacy: boolean;
  adult: boolean;
  newsletter: boolean;
};

export type ConsentsResponse = {
  version: string;
  consents_current: boolean;
};

export type ResponseLike = {
  ok: boolean;
  status: number;
  headers: {
    get(name: string): string | null;
  };
  text(): Promise<string>;
};

export type FetchLike = (input: string, init?: RequestInit) => Promise<ResponseLike>;

export type ApiTokenStore = {
  getToken(): Promise<string | null>;
  clearToken(): Promise<void>;
};

export type ApiClientOptions = {
  baseUrl?: string;
  fetchImpl?: FetchLike;
  tokenStore?: ApiTokenStore;
  onUnauthorized?: () => void;
  onConsentsRequired?: (requiredVersion: string | null) => void;
};

export type RequestOptions = {
  method?: 'GET' | 'POST' | 'PATCH' | 'DELETE';
  body?: unknown;
  authenticated?: boolean;
  skipUnauthorizedHandler?: boolean;
};

type ApiErrorEnvelope = {
  error?: {
    code?: unknown;
    message?: unknown;
    details?: unknown;
  };
};

export class ApiRequestError extends Error {
  readonly status: number;
  readonly code: string;
  readonly retryAfterSeconds: number | null;
  readonly details: Record<string, unknown> | null;
  readonly fieldErrors: Record<string, string[]>;

  constructor(
    status: number,
    code: string,
    message: string,
    extra?: {
      retryAfterSeconds?: number | null;
      details?: Record<string, unknown> | null;
      fieldErrors?: Record<string, string[]>;
    }
  ) {
    super(message);
    this.name = 'ApiRequestError';
    this.status = status;
    this.code = code;
    this.retryAfterSeconds = extra?.retryAfterSeconds ?? null;
    this.details = extra?.details ?? null;
    this.fieldErrors = extra?.fieldErrors ?? {};
  }
}

export function getApiBaseUrl(): string {
  const configured = process.env.EXPO_PUBLIC_API_URL;
  if (typeof configured === 'string' && configured.trim() !== '') {
    return configured.trim().replace(/\/+$/, '');
  }
  return DEFAULT_API_URL;
}

export function getServicePageUrl(slug: 'regulamin' | 'prywatnosc'): string {
  return `${getApiBaseUrl()}/${slug}`;
}

export function parseRetryAfterSeconds(raw: string | null): number | null {
  if (!raw || raw.trim() === '') {
    return null;
  }
  const trimmed = raw.trim();
  if (/^\d+$/.test(trimmed)) {
    const seconds = Number.parseInt(trimmed, 10);
    return seconds > 0 ? seconds : null;
  }
  const timestamp = Date.parse(trimmed);
  if (Number.isNaN(timestamp)) {
    return null;
  }
  const diffSeconds = Math.ceil((timestamp - Date.now()) / 1000);
  return diffSeconds > 0 ? diffSeconds : 1;
}

function extractFieldErrors(details: Record<string, unknown> | null): Record<string, string[]> {
  if (!details) {
    return {};
  }
  const result: Record<string, string[]> = {};
  for (const [key, value] of Object.entries(details)) {
    if (Array.isArray(value)) {
      const messages = value.filter((item): item is string => typeof item === 'string' && item.trim() !== '');
      if (messages.length > 0) {
        result[key] = messages;
      }
    }
  }
  return result;
}

function parseJsonSafe(raw: string): unknown {
  if (raw.trim() === '') {
    return null;
  }
  try {
    return JSON.parse(raw);
  } catch {
    return null;
  }
}

export function createApiClient(options: ApiClientOptions = {}) {
  const fetchFn: FetchLike = options.fetchImpl ?? ((url, init) => fetch(url, init));

  async function request<T>(path: string, reqOptions: RequestOptions = {}): Promise<T> {
    const baseUrl = (options.baseUrl ?? getApiBaseUrl()).replace(/\/+$/, '');
    const normalizedPath = path.startsWith('/') ? path : `/${path}`;
    const url = `${baseUrl}${normalizedPath}`;

    const headers: Record<string, string> = {
      Accept: 'application/json',
    };

    if (reqOptions.body !== undefined) {
      headers['Content-Type'] = 'application/json';
    }

    if (reqOptions.authenticated !== false && options.tokenStore) {
      const token = await options.tokenStore.getToken();
      if (token) {
        headers.Authorization = `Bearer ${token}`;
      }
    }

    let response: ResponseLike;
    try {
      response = await fetchFn(url, {
        method: reqOptions.method ?? 'GET',
        headers,
        body: reqOptions.body !== undefined ? JSON.stringify(reqOptions.body) : undefined,
      });
    } catch {
      throw new ApiRequestError(0, 'network_error', 'Brak połączenia');
    }

    const rawText = await response.text();
    const parsed = parseJsonSafe(rawText);

    if (response.ok) {
      if (parsed && typeof parsed === 'object' && 'data' in parsed) {
        return (parsed as { data: T }).data;
      }
      return parsed as T;
    }

    const envelope = (parsed && typeof parsed === 'object' ? parsed : {}) as ApiErrorEnvelope;
    const errorObj = envelope.error;
    const code = typeof errorObj?.code === 'string' ? errorObj.code : 'unknown_error';
    const serverMessage =
      typeof errorObj?.message === 'string' && errorObj.message.trim() !== ''
        ? errorObj.message.trim()
        : null;
    const details =
      errorObj?.details && typeof errorObj.details === 'object' && !Array.isArray(errorObj.details)
        ? (errorObj.details as Record<string, unknown>)
        : null;

    if (response.status === 401) {
      if (!reqOptions.skipUnauthorizedHandler) {
        await options.tokenStore?.clearToken();
        options.onUnauthorized?.();
      }
      throw new ApiRequestError(
        401,
        code,
        serverMessage ?? 'Sesja wygasła. Zaloguj się ponownie.',
        { details }
      );
    }

    if (response.status === 429) {
      const retryHeader =
        response.headers.get('Retry-After') ?? response.headers.get('retry-after');
      const retryAfterSeconds = parseRetryAfterSeconds(retryHeader);
      const rateMessage =
        retryAfterSeconds !== null
          ? `Zbyt wiele prób. Spróbuj ponownie za ${retryAfterSeconds} s.`
          : serverMessage ?? 'Zbyt wiele prób. Spróbuj ponownie później.';

      throw new ApiRequestError(429, code === 'unknown_error' ? 'rate_limit_exceeded' : code, rateMessage, {
        retryAfterSeconds,
        details,
      });
    }

    if (response.status === 403 && code === 'consents_required') {
      const requiredVersion =
        typeof details?.required_version === 'string' ? details.required_version : null;
      options.onConsentsRequired?.(requiredVersion);
      throw new ApiRequestError(
        403,
        'consents_required',
        serverMessage ?? 'Wymagana jest akceptacja aktualnej wersji regulaminu i polityki prywatności.',
        { details }
      );
    }

    const fieldErrors = response.status === 422 ? extractFieldErrors(details) : {};
    throw new ApiRequestError(
      response.status,
      code,
      serverMessage ?? 'Nie udało się przetworzyć żądania.',
      { details, fieldErrors }
    );
  }

  return {
    request,
    bootstrap: () => request<BootstrapData>('/api/v1/bootstrap', { authenticated: false }),
    login: (payload: LoginPayload) =>
      request<LoginResponse>('/api/v1/auth/login', {
        method: 'POST',
        body: payload,
        authenticated: false,
        skipUnauthorizedHandler: true,
      }),
    register: (payload: RegisterPayload) =>
      request<RegisterResponse>('/api/v1/auth/register', {
        method: 'POST',
        body: payload,
        authenticated: false,
      }),
    logout: () => request<{ logged_out: boolean }>('/api/v1/auth/logout', { method: 'POST' }),
    getMe: () => request<UserProfile>('/api/v1/me'),
    updateMe: (payload: { name?: string; city?: string | null }) =>
      request<UserProfile>('/api/v1/me', { method: 'PATCH', body: payload }),
    deleteMe: (currentPassword: string) =>
      request<{ deleted: boolean }>('/api/v1/me', {
        method: 'DELETE',
        body: { current_password: currentPassword },
      }),
    acceptConsents: (payload: ConsentsPayload) =>
      request<ConsentsResponse>('/api/v1/consents', { method: 'POST', body: payload }),
    getDevices: () => request<MobileDevice[]>('/api/v1/auth/devices'),
    revokeDevice: (id: number) =>
      request<{ revoked: boolean }>(`/api/v1/auth/devices/${id}`, { method: 'DELETE' }),
    revokeOtherDevices: () =>
      request<{ revoked_count: number }>('/api/v1/auth/devices', { method: 'DELETE' }),
  };
}

export type ApiClient = ReturnType<typeof createApiClient>;
