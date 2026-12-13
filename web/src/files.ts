/**
 * Copies the chosen file into memory, so that editing it on disk afterwards cannot
 * change what gets sent.
 */
export async function snapshot(file: File): Promise<File> {
  return new File([await file.arrayBuffer()], file.name, { type: 'text/csv' });
}
