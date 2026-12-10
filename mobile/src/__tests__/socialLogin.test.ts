import { appleFullName, collectSocialCredential, isCancelError, readSocialFlags } from '@/lib/socialLogin';

describe('logowanie przez Google i Apple', () => {
  it('odczytuje flagi z bootstrapu, domyślnie wyłączone', () => {
    expect(readSocialFlags(null)).toEqual({ google: false, apple: false });
    expect(readSocialFlags({ social_login: { google: true } })).toEqual({ google: true, apple: false });
  });

  it('składa imię i nazwisko Apple albo zwraca null', () => {
    expect(appleFullName({ givenName: 'Jan', familyName: ' Kowalski ' })).toBe('Jan Kowalski');
    expect(appleFullName({ givenName: null, familyName: '' })).toBeNull();
    expect(appleFullName(null)).toBeNull();
  });

  it('mapuje odpowiedź Google na poświadczenie', async () => {
    const result = await collectSocialCredential('google', {
      google: async () => ({ type: 'success', data: { idToken: 'tok' } }),
      apple: jest.fn(),
    });
    expect(result).toEqual({ status: 'ok', credential: { provider: 'google', idToken: 'tok', fullName: null } });
  });

  it('mapuje odpowiedź Apple wraz z imieniem', async () => {
    const result = await collectSocialCredential('apple', {
      google: jest.fn(),
      apple: async () => ({ identityToken: 'jwt', fullName: { givenName: 'Ola', familyName: 'Nowak' } }),
    });
    expect(result).toEqual({ status: 'ok', credential: { provider: 'apple', idToken: 'jwt', fullName: 'Ola Nowak' } });
  });

  it('anulowanie przez użytkownika nie jest błędem', async () => {
    const native = {
      google: async () => ({ type: 'cancelled' as const }),
      apple: async () => {
        throw Object.assign(new Error('anulowano'), { code: 'ERR_REQUEST_CANCELED' });
      },
    };
    expect(await collectSocialCredential('google', native)).toEqual({ status: 'cancelled' });
    expect(await collectSocialCredential('apple', native)).toEqual({ status: 'cancelled' });
    expect(isCancelError({ code: '-5' })).toBe(true);
  });

  it('inne błędy są rzucane dalej', async () => {
    await expect(
      collectSocialCredential('apple', {
        google: jest.fn(),
        apple: async () => {
          throw Object.assign(new Error('awaria'), { code: 'ERR_REQUEST_FAILED' });
        },
      })
    ).rejects.toThrow('awaria');
  });
});
