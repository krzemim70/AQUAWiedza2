jest.mock('@/global.css', () => ({}));

import { Spacing } from '../constants/theme';

describe('stałe motywu', () => {
  it('skala odstępów rośnie monotonicznie', () => {
    const values = Object.values(Spacing);
    values.forEach((value, index) => {
      if (index > 0) expect(value).toBeGreaterThan(values[index - 1]);
    });
  });
});
