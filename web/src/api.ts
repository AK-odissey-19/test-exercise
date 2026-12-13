/** Client for the endpoints in specs/001-northbank-import/contracts/api.md. */

export interface Totals {
  registrations: number;
  first_deposits: number;
  commission_minor: number;
}

export const METRICS = ['registrations', 'first_deposits', 'commission_minor'] as const;
export type Metric = (typeof METRICS)[number];

export const METRIC_LABELS: Record<Metric, string> = {
  registrations: 'Registrations',
  first_deposits: 'First deposits',
  commission_minor: 'Commission',
};

export interface PreviewDay {
  day: string;
  before: Totals | null;
  after: Totals;
  removed_codes: string[];
  unassigned_codes: string[];
}

export interface Preview {
  file_sha256: string;
  stale: boolean;
  unchanged: boolean;
  import_id: number | null;
  days: PreviewDay[];
}

/** A preview also identifies the data it was compared with; import sends that back. */
export interface FilePreview extends Preview {
  state_token: string;
}

export interface CampaignRow extends Totals {
  campaign: number | string | null;
}

export interface ReconcileDay {
  day: string;
  portal: Totals | null;
  dashboard: Totals;
  differences: string[];
  missing?: boolean;
}

export interface Reconciliation {
  match: boolean;
  days: ReconcileDay[];
}

export interface LineError {
  line: number | null;
  message: string;
}

export class ApiError extends Error {
  constructor(
    message: string,
    /** HTTP status, or null when no usable response arrived. */
    readonly status: number | null,
    readonly errors: LineError[] = [],
    readonly code: string | null = null,
  ) {
    super(message);
    this.name = 'ApiError';
  }
}

type Json = Record<string, unknown>;

const isObject = (value: unknown): value is Json => typeof value === 'object' && value !== null;

const isTotals = (value: unknown): boolean =>
  isObject(value) && METRICS.every((metric) => Number.isSafeInteger(value[metric]));

const isStrings = (value: unknown): boolean =>
  Array.isArray(value) && value.every((item) => typeof item === 'string');

/** Accepts both the contract's error list and Laravel's per-field `errors` object. */
function lineErrors(errors: unknown): LineError[] {
  if (Array.isArray(errors)) {
    return errors.filter(isObject).map((error) => ({
      line: typeof error.line === 'number' ? error.line : null,
      message: String(error.message),
    }));
  }
  if (isObject(errors)) {
    return Object.values(errors)
      .flat()
      .map((message) => ({ line: null, message: String(message) }));
  }
  return [];
}

function fallbackMessage(status: number): string {
  if (status === 413) return 'The file is too large. The limit is 5 MB.';
  if (status === 502 || status === 503 || status === 504) {
    return 'The service is not reachable. Please try again in a moment.';
  }
  return `The server returned an error (HTTP ${status}).`;
}

async function request(url: string, init?: RequestInit): Promise<unknown> {
  let response: Response;
  try {
    response = await fetch(url, { ...init, headers: { Accept: 'application/json' } });
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') throw error;
    throw new ApiError('Could not reach the server.', null);
  }

  const body: unknown = await response.json().catch(() => null);

  if (!response.ok) {
    const message = isObject(body) && typeof body.message === 'string' ? body.message : '';
    throw new ApiError(
      message || fallbackMessage(response.status),
      response.status,
      isObject(body) ? lineErrors(body.errors) : [],
      isObject(body) && typeof body.code === 'string' ? body.code : null,
    );
  }

  return body;
}

const unexpected = () => new ApiError('The server sent a response this screen does not understand.', null);

function toPreview(body: unknown): Preview {
  const data = isObject(body) ? body.data : null;
  const valid =
    isObject(data) &&
    typeof data.stale === 'boolean' &&
    typeof data.unchanged === 'boolean' &&
    Array.isArray(data.days) &&
    data.days.every(
      (day) =>
        isObject(day) &&
        typeof day.day === 'string' &&
        (day.before === null || isTotals(day.before)) &&
        isTotals(day.after) &&
        isStrings(day.removed_codes) &&
        isStrings(day.unassigned_codes),
    );
  if (!valid) throw unexpected();
  return data as unknown as Preview;
}

export async function previewImport(file: File): Promise<FilePreview> {
  const form = new FormData();
  form.append('file', file);
  const preview = toPreview(await request('/api/partners/northbank/preview', { method: 'POST', body: form }));
  if (!('state_token' in preview) || typeof preview.state_token !== 'string') throw unexpected();
  return preview as FilePreview;
}

export async function applyImport(file: File, stateToken: string, force: boolean): Promise<Preview> {
  const form = new FormData();
  form.append('file', file);
  form.append('expected_state', stateToken);
  // "1" rather than "true": Laravel's boolean rule does not accept the string "true".
  if (force) form.append('force', '1');
  return toPreview(await request('/api/partners/northbank/imports', { method: 'POST', body: form }));
}

export async function fetchSummary(day: string, signal: AbortSignal): Promise<CampaignRow[]> {
  const query = new URLSearchParams({ partner: 'northbank_za', day });
  const body = await request(`/reports/partners-summary?${query.toString()}`, { signal });
  const rows = isObject(body) ? body.data : null;
  if (!Array.isArray(rows) || !rows.every(isTotals)) throw unexpected();
  return rows as CampaignRow[];
}

export async function reconcile(file: File, from: string, to: string): Promise<Reconciliation> {
  const form = new FormData();
  form.append('file', file);
  form.append('partner', 'northbank_za');
  if (from && to) {
    form.append('from', from);
    form.append('to', to);
  }
  const body = await request('/reconcile', { method: 'POST', body: form });
  const valid =
    isObject(body) &&
    typeof body.match === 'boolean' &&
    Array.isArray(body.days) &&
    body.days.every(
      (day) =>
        isObject(day) &&
        typeof day.day === 'string' &&
        (day.portal === null || isTotals(day.portal)) &&
        isTotals(day.dashboard) &&
        isStrings(day.differences),
    );
  if (!valid) throw unexpected();
  return body as unknown as Reconciliation;
}
