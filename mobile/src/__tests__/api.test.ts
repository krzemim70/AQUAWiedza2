import {
  ApiRequestError,
  DEFAULT_API_URL,
  createApiClient,
  isApiUrlAllowed,
  getApiBaseUrl,
  parseRetryAfterSeconds,
  type ApiTokenStore,
  type ResponseLike,
} from '@/lib/api';

function makeResponse(
  status: number,
  body: unknown,
  headersMap: Record<string, string> = {}
): ResponseLike {
  const normalized: Record<string, string> = {};
  for (const [key, value] of Object.entries(headersMap)) {
    normalized[key.toLowerCase()] = value;
  }

  return {
    ok: status >= 200 && status < 300,
    status,
    headers: {
      get(name: string) {
        return normalized[name.toLowerCase()] ?? null;
      },
    },
    async text() {
      return typeof body === 'string' ? body : JSON.stringify(body);
    },
  };
}

describe('klient API', () => {
  const originalApiUrl = process.env.EXPO_PUBLIC_API_URL;

  afterEach(() => {
    if (originalApiUrl === undefined) {
      delete process.env.EXPO_PUBLIC_API_URL;
    } else {
      process.env.EXPO_PUBLIC_API_URL = originalApiUrl;
    }
  });

  it('używa domyślnego adresu http://localhost:8000 oraz obsługuje EXPO_PUBLIC_API_URL', () => {
    delete process.env.EXPO_PUBLIC_API_URL;
    expect(getApiBaseUrl()).toBe(DEFAULT_API_URL);

    process.env.EXPO_PUBLIC_API_URL = 'https://api.aikwarium.pl///';
    expect(getApiBaseUrl()).toBe('https://api.aikwarium.pl');
  });

  it('wysyła nagłówki Accept: application/json oraz Authorization: Bearer z tokenu', async () => {
    const fetchMock = jest.fn(async () =>
      makeResponse(200, { data: { id: 1, name: 'Jan' } })
    );
    const tokenStore: ApiTokenStore = {
      getToken: jest.fn(async () => 'akw_app_sekretny_token'),
      clearToken: jest.fn(async () => {}),
    };

    const client = createApiClient({
      baseUrl: 'http://localhost:8000',
      fetchImpl: fetchMock,
      tokenStore,
    });

    const data = await client.getMe();

    expect(data).toEqual({ id: 1, name: 'Jan' });
    expect(fetchMock).toHaveBeenCalledWith(
      'http://localhost:8000/api/v1/me',
      expect.objectContaining({
        method: 'GET',
        headers: expect.objectContaining({
          Accept: 'application/json',
          Authorization: 'Bearer akw_app_sekretny_token',
        }),
      })
    );
  });

  it('czyści token i wywołuje onUnauthorized po odpowiedzi 401 na chronionym żądaniu', async () => {
    const fetchMock = jest.fn(async () =>
      makeResponse(401, {
        error: {
          code: 'token_expired',
          message: 'Sesja urządzenia wygasła. Zaloguj się ponownie.',
        },
      })
    );
    const clearToken = jest.fn(async () => {});
    const onUnauthorized = jest.fn();
    const client = createApiClient({
      baseUrl: 'http://localhost:8000',
      fetchImpl: fetchMock,
      tokenStore: {
        getToken: async () => 'wygasly-token',
        clearToken,
      },
      onUnauthorized,
    });

    await expect(client.getMe()).rejects.toMatchObject({
      status: 401,
      code: 'token_expired',
    });

    expect(clearToken).toHaveBeenCalledTimes(1);
    expect(onUnauthorized).toHaveBeenCalledTimes(1);
  });

  it('nie wywołuje onUnauthorized przy błędnych danych logowania (401 z /auth/login)', async () => {
    const fetchMock = jest.fn(async () =>
      makeResponse(401, {
        error: {
          code: 'invalid_credentials',
          message: 'Nieprawidłowy e-mail lub hasło.',
        },
      })
    );
    const clearToken = jest.fn(async () => {});
    const onUnauthorized = jest.fn();
    const client = createApiClient({
      baseUrl: 'http://localhost:8000',
      fetchImpl: fetchMock,
      tokenStore: {
        getToken: async () => null,
        clearToken,
      },
      onUnauthorized,
    });

    await expect(
      client.login({
        email: 'jan@example.pl',
        password: 'zle',
        device_name: 'Pixel 9',
      })
    ).rejects.toMatchObject({
      status: 401,
      code: 'invalid_credentials',
      message: 'Nieprawidłowy e-mail lub hasło.',
    });

    expect(clearToken).not.toHaveBeenCalled();
    expect(onUnauthorized).not.toHaveBeenCalled();
  });

  it('zwraca komunikat z czasem oczekiwania po odpowiedzi 429 z nagłówkiem Retry-After', async () => {
    const fetchMock = jest.fn(async () =>
      makeResponse(
        429,
        {
          error: {
            code: 'rate_limit_exceeded',
            message: 'Zbyt wiele prób. Spróbuj ponownie później.',
          },
        },
        { 'Retry-After': '45' }
      )
    );
    const client = createApiClient({
      baseUrl: 'http://localhost:8000',
      fetchImpl: fetchMock,
    });

    let caught: unknown;
    try {
      await client.bootstrap();
    } catch (error) {
      caught = error;
    }

    expect(caught).toBeInstanceOf(ApiRequestError);
    const apiError = caught as ApiRequestError;
    expect(apiError.status).toBe(429);
    expect(apiError.code).toBe('rate_limit_exceeded');
    expect(apiError.retryAfterSeconds).toBe(45);
    expect(apiError.message).toContain('45 s');
  });

  it('zwraca komunikat „Brak połączenia” przy błędzie sieci', async () => {
    const fetchMock = jest.fn(async () => {
      throw new TypeError('Network request failed');
    });
    const client = createApiClient({
      baseUrl: 'http://localhost:8000',
      fetchImpl: fetchMock,
    });

    await expect(client.bootstrap()).rejects.toMatchObject({
      status: 0,
      code: 'network_error',
      message: 'Brak połączenia',
    });
  });

  it('powiadamia o wymogu ponownej akceptacji zgód po odpowiedzi 403 consents_required', async () => {
    const fetchMock = jest.fn(async () =>
      makeResponse(403, {
        error: {
          code: 'consents_required',
          message: 'Wymagana jest akceptacja aktualnej wersji regulaminu.',
          details: { required_version: '3' },
        },
      })
    );
    const onConsentsRequired = jest.fn();
    const client = createApiClient({
      baseUrl: 'http://localhost:8000',
      fetchImpl: fetchMock,
      onConsentsRequired,
    });

    await expect(client.getMe()).rejects.toMatchObject({
      status: 403,
      code: 'consents_required',
    });

    expect(onConsentsRequired).toHaveBeenCalledWith('3');
  });

  it('odczytuje błędy walidacji pól z odpowiedzi 422', async () => {
    const fetchMock = jest.fn(async () =>
      makeResponse(422, {
        error: {
          code: 'validation_failed',
          message: 'Podane dane są nieprawidłowe.',
          details: {
            current_password: ['Podane hasło jest nieprawidłowe.'],
          },
        },
      })
    );
    const client = createApiClient({
      baseUrl: 'http://localhost:8000',
      fetchImpl: fetchMock,
    });

    await expect(client.deleteMe('zle')).rejects.toMatchObject({
      status: 422,
      code: 'validation_failed',
      fieldErrors: {
        current_password: ['Podane hasło jest nieprawidłowe.'],
      },
    });
  });

  it('poprawnie parsuje nagłówek Retry-After', () => {
    expect(parseRetryAfterSeconds('30')).toBe(30);
    expect(parseRetryAfterSeconds('0')).toBeNull();
    expect(parseRetryAfterSeconds('')).toBeNull();
    expect(parseRetryAfterSeconds(null)).toBeNull();
  });

  it('odrzuca adres API bez https poza trybem deweloperskim', () => {
    expect(isApiUrlAllowed('http://api.example.pl', false)).toBe(false);
    expect(isApiUrlAllowed('https://api.example.pl', false)).toBe(true);
    expect(isApiUrlAllowed('http://localhost:8000', true)).toBe(true);
  });
});

