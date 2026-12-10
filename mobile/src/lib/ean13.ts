import { isValidEan13, normalizeBarcodeInput } from '@/lib/supplies';

// Standardowe tabele kodowania EAN-13 (ISO/IEC 15420).
const L_CODES: readonly string[] = [
  '0001101',
  '0011001',
  '0010011',
  '0111101',
  '0100011',
  '0110001',
  '0101111',
  '0111011',
  '0110111',
  '0001011',
];

const G_CODES: readonly string[] = [
  '0100111',
  '0110011',
  '0011011',
  '0100001',
  '0011101',
  '0111001',
  '0000101',
  '0010001',
  '0001001',
  '0010111',
];

const R_CODES: readonly string[] = [
  '1110010',
  '1100110',
  '1101100',
  '1000010',
  '1011100',
  '1001110',
  '1010000',
  '1000100',
  '1001000',
  '1110100',
];

// Wzorzec parzystości L/G dla cyfr 2..7 w zależności od pierwszej cyfry EAN-13.
const FIRST_DIGIT_PARITY: readonly string[] = [
  'LLLLLL',
  'LLGLGG',
  'LLGGLG',
  'LLGGGL',
  'LGLLGG',
  'LGGLLG',
  'LGGGLL',
  'LGLGLG',
  'LGLGGL',
  'LGGLGL',
];

export type Ean13BarcodeEncoded = {
  code: string;
  formattedDigits: string;
  modules: string; // dokładnie 95 znaków '0' lub '1'
};

export function formatEan13Digits(code: string): string {
  const clean = normalizeBarcodeInput(code);
  if (clean.length !== 13) {
    return clean;
  }
  return `${clean.slice(0, 1)} ${clean.slice(1, 7)} ${clean.slice(7, 13)}`;
}

/**
 * Waliduje kod EAN-13 za pomocą istniejącej funkcji `isValidEan13` z `lib/supplies.ts`
 * i zwraca 95-modułowy wzorzec pasków do bezbibliotekowego renderowania przez View.
 */
export function encodeEan13Barcode(raw?: string | null): Ean13BarcodeEncoded | null {
  if (typeof raw !== 'string') {
    return null;
  }
  const code = normalizeBarcodeInput(raw);
  if (!isValidEan13(code)) {
    return null;
  }

  const firstDigit = Number(code[0]);
  const parityPattern = FIRST_DIGIT_PARITY[firstDigit];
  if (!parityPattern) {
    return null;
  }

  let modules = '101'; // lewy znacznik
  for (let i = 0; i < 6; i += 1) {
    const digit = Number(code[i + 1]);
    const parity = parityPattern[i];
    modules += (parity === 'G' ? G_CODES[digit] : L_CODES[digit]) ?? '';
  }
  modules += '01010'; // środkowy znacznik
  for (let i = 0; i < 6; i += 1) {
    const digit = Number(code[i + 7]);
    modules += R_CODES[digit] ?? '';
  }
  modules += '101'; // prawy znacznik

  if (modules.length !== 95) {
    return null;
  }

  return {
    code,
    formattedDigits: formatEan13Digits(code),
    modules,
  };
}
