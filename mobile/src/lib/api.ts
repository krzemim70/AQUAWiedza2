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

export type TankTypeValue =
  | 'Nano / Krewetkarium'
  | 'Ogólne / Towarzyskie'
  | 'Roślinne'
  | 'Biotop Twardowodny (Malawi/Tanganika)'
  | 'Specjalistyczne';

export type TankSizeBand = 'nano' | 'small' | 'medium' | 'large' | 'huge';

export type MeasurementMethodValue = 'strip' | 'drop' | 'meter' | 'sensor';

export type MeasurementParamKey =
  | 'ph'
  | 'temp_c'
  | 'kh'
  | 'gh'
  | 'no3'
  | 'po4'
  | 'no2'
  | 'nh4'
  | 'ec_us_cm';

export type MeasurementValuesMap = Record<MeasurementParamKey, number | null>;

export type MeasurementSummary = {
  id: number;
  measured_at: string | null;
  method: MeasurementMethodValue | string | null;
  values: Partial<MeasurementValuesMap>;
};

export type MeasurementItem = {
  id: number;
  tank_id: number;
  measured_at: string | null;
  source: string;
  method: MeasurementMethodValue | string | null;
  calibration_status: string | null;
  device_sensor_id: string | null;
  idempotency_key: string | null;
  values: Partial<MeasurementValuesMap>;
  warnings: string[];
};

export type MeasurementsListMeta = {
  full_history: boolean;
  limit: number;
};

export type MeasurementsListResponse = {
  data: MeasurementItem[];
  meta: MeasurementsListMeta;
};

export type TankSummary = {
  id: number;
  name: string;
  type: TankTypeValue | string;
  volume_liters: number | null;
  size_band: TankSizeBand | string | null;
  size_band_label: string | null;
  latest_measurement: MeasurementSummary | null;
};

export type TanksListMeta = {
  tank_count: number;
  tank_limit: number | null;
  can_add: boolean;
};

export type TanksListResponse = {
  data: TankSummary[];
  meta: TanksListMeta;
};

export type TankLivestockItem = {
  id: number;
  area: 'fauna' | 'flora' | string;
  catalog_id: string;
  name: string | null;
  quantity: number;
};

export type TankEquipmentItem = {
  id: number;
  area: string;
  catalog_id: string;
  name: string | null;
  quantity: number;
  installed_on: string | null;
};

export type TankDetail = TankSummary & {
  fish_size_band: string | null;
  temp_band: string | null;
  ph_band: string | null;
  notes: string | null;
  created_at: string | null;
  updated_at: string | null;
  livestock: TankLivestockItem[];
  equipment: TankEquipmentItem[];
};

export type CreateTankPayload = {
  name: string;
  type: TankTypeValue;
  volume_liters: number;
};

export type CreateMeasurementPayload = {
  idempotency_key: string;
  measured_at: string;
  method?: MeasurementMethodValue | null;
  values: Partial<Record<MeasurementParamKey, number | null>>;
};

export type EvidenceItem = {
  column: string;
  value: string;
  record_id: string;
  batch: string | number | null;
  source: string | null;
  text: string;
};

export type WaterHintProduct = {
  name: string;
  area: string;
  catalog_id: string;
  source_label: string | null;
  source_ref: string | null;
  evidence: EvidenceItem;
};

export type WaterHintItem = {
  parameter: string;
  message: string;
  review_stock: boolean;
  product_direction: string | null;
  product_block_reason: string | null;
  product: WaterHintProduct | null;
  evidence: EvidenceItem[];
};

export type WaterHintsReport = {
  measurement: MeasurementItem;
  age_in_days: number;
  stale: boolean;
  hints: WaterHintItem[];
  product: WaterHintProduct | null;
  product_block_reason: string | null;
};

export type SaveMeasurementResponse = {
  measurement: MeasurementItem;
  water_hints: WaterHintsReport | null;
};

export type TrendPointItem = {
  measured_at: string | null;
  value: number;
  method: string | null;
};

export type TrendRowItem = {
  measured_at: string | null;
  value: number;
  method_label: string | null;
  warnings: string[];
};

export type ParameterTrendItem = {
  parameter: string;
  label: string;
  point_count: number;
  min_points: number;
  enough_data: boolean;
  first_value: number | null;
  last_value: number | null;
  delta: number | null;
  rate_per_day: number | null;
  mixed_methods: boolean;
  has_unspecified_method: boolean;
  methods: string[];
  status_message: string | null;
  has_stock_range_support: boolean;
  stock_ranges: Array<{ min: number | null; max: number | null; label: string }>;
  points: TrendPointItem[];
  rows: TrendRowItem[];
};

export type MeasurementTrendsReport = {
  window_days: number;
  available_windows: number[];
  min_points: number;
  trends: ParameterTrendItem[];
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
  onRequestSuccess?: () => void;
};

export type RequestOptions = {
  method?: 'GET' | 'POST' | 'PATCH' | 'DELETE';
  body?: unknown;
  authenticated?: boolean;
  skipUnauthorizedHandler?: boolean;
  skipSuccessHandler?: boolean;
  unwrapData?: boolean;
  headers?: Record<string, string>;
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

export function isApiUrlAllowed(url: string, isDev: boolean): boolean {
  return isDev || /^https:\/\//i.test(url.trim());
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
    if (!isApiUrlAllowed(baseUrl, __DEV__)) {
      throw new ApiRequestError(0, 'insecure_api_url', 'Błąd konfiguracji: adres API musi używać HTTPS.');
    }
    const normalizedPath = path.startsWith('/') ? path : `/${path}`;
    const url = `${baseUrl}${normalizedPath}`;

    const headers: Record<string, string> = {
      Accept: 'application/json',
      ...(reqOptions.headers ?? {}),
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
      if (!reqOptions.skipSuccessHandler) {
        options.onRequestSuccess?.();
      }
      if (reqOptions.unwrapData !== false && parsed && typeof parsed === 'object' && 'data' in parsed) {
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
    getTanks: () =>
      request<TanksListResponse>('/api/v1/tanks', {
        unwrapData: false,
      }),
    createTank: (payload: CreateTankPayload) =>
      request<TankDetail>('/api/v1/tanks', {
        method: 'POST',
        body: payload,
      }),
    getTank: (tankId: number) => request<TankDetail>(`/api/v1/tanks/${tankId}`),
    getTankMeasurements: (tankId: number, limit?: number) => {
      const query = typeof limit === 'number' ? `?limit=${encodeURIComponent(String(limit))}` : '';
      return request<MeasurementsListResponse>(`/api/v1/tanks/${tankId}/measurements${query}`, {
        unwrapData: false,
      });
    },
    saveMeasurement: (
      tankId: number,
      payload: CreateMeasurementPayload,
      extra?: { skipSuccessHandler?: boolean }
    ) =>
      request<SaveMeasurementResponse>(`/api/v1/tanks/${tankId}/measurements`, {
        method: 'POST',
        body: payload,
        headers: payload.idempotency_key
          ? { 'Idempotency-Key': payload.idempotency_key }
          : undefined,
        skipSuccessHandler: extra?.skipSuccessHandler,
      }),
    getWaterHints: (tankId: number) =>
      request<WaterHintsReport | null>(`/api/v1/tanks/${tankId}/water-hints`),
    getTrends: (tankId: number, days?: number) => {
      const query = typeof days === 'number' ? `?days=${encodeURIComponent(String(days))}` : '';
      return request<MeasurementTrendsReport>(`/api/v1/tanks/${tankId}/trends${query}`);
    },
  };
}

export type ApiClient = ReturnType<typeof createApiClient>;
