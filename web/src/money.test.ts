import { describe, expect, it } from 'vitest';
import { formatZar } from './money';

describe('formatZar', () => {
  it.each([
    [0, 'R 0.00'],
    [5, 'R 0.05'],
    [16970, 'R 169.70'],
    [-75, '-R 0.75'],
    [-100, '-R 1.00'],
    [123456789, 'R 1,234,567.89'],
    [-100000, '-R 1,000.00'],
    [Number.MAX_SAFE_INTEGER, 'R 90,071,992,547,409.91'],
  ])('formats %i minor units as %s', (minor, expected) => {
    expect(formatZar(minor)).toBe(expected);
  });

  it('has no sign for negative zero', () => {
    expect(formatZar(-0)).toBe('R 0.00');
  });

  it('refuses values that are not exact integers', () => {
    expect(formatZar(1.5)).toBe('invalid amount');
    expect(formatZar(Number.NaN)).toBe('invalid amount');
    expect(formatZar(2 ** 53)).toBe('invalid amount');
  });
});
