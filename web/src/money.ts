/**
 * Formats integer minor units (cents) as rand. BigInt keeps the whole calculation
 * in integers, so no amount is ever divided as a floating point number.
 */
export function formatZar(minor: number): string {
  if (!Number.isSafeInteger(minor)) return 'invalid amount';

  const value = BigInt(minor);
  const absolute = value < 0n ? -value : value;
  const rand = (absolute / 100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  const cents = (absolute % 100n).toString().padStart(2, '0');

  return `${value < 0n ? '-' : ''}R ${rand}.${cents}`;
}
