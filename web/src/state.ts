/** Rules of the import screen, kept free of React so they can be tested directly. */
import { METRICS, type FilePreview, type Metric, type Preview, type PreviewDay, type ApiError, type LineError } from './api';

export type ImportStatus = 'empty' | 'previewing' | 'ready' | 'importing' | 'imported' | 'failed';

export interface Failure {
  message: string;
  errors: LineError[];
}

export interface ImportState {
  /** Increases with every file choice; replies for an older choice are ignored. */
  selection: number;
  fileName: string;
  /** In-memory copy of the chosen file: preview and import send exactly these bytes. */
  file: File | null;
  status: ImportStatus;
  preview: Preview | null;
  /** Token of the shown preview; null whenever that preview may not be imported. */
  stateToken: string | null;
  force: boolean;
  failure: Failure | null;
}

export type ImportAction =
  | { type: 'selected'; selection: number; fileName: string }
  | { type: 'cleared'; selection: number }
  | { type: 'fileRead'; selection: number; file: File }
  | { type: 'previewRequested' }
  | { type: 'previewSucceeded'; selection: number; preview: FilePreview }
  | { type: 'forceChanged'; force: boolean }
  | { type: 'importRequested' }
  | { type: 'importSucceeded'; selection: number; result: Preview }
  | { type: 'importRefused'; selection: number; code: string | null; message: string }
  | { type: 'failed'; selection: number; failure: Failure };

export const initialState: ImportState = {
  selection: 0,
  fileName: '',
  file: null,
  status: 'empty',
  preview: null,
  stateToken: null,
  force: false,
  failure: null,
};

export function canImport(state: ImportState): boolean {
  const { status, file, preview, stateToken, force } = state;
  if (status !== 'ready' || !file || !preview || stateToken === null || preview.unchanged) return false;
  return !preview.stale || force;
}

/** Force is sent only when the shown preview is stale and the box is ticked. */
export function shouldForce(state: ImportState): boolean {
  return state.preview?.stale === true && state.force;
}

function outdated(state: ImportState, failure: Failure): ImportState {
  return { ...state, status: 'failed', preview: null, stateToken: null, force: false, failure };
}

export function importReducer(state: ImportState, action: ImportAction): ImportState {
  switch (action.type) {
    case 'selected':
      return {
        ...initialState,
        selection: action.selection,
        fileName: action.fileName,
        status: 'previewing',
      };
    case 'cleared':
      return { ...initialState, selection: action.selection };
    case 'previewRequested':
      if (!state.file || state.status === 'importing') return state;
      return { ...state, status: 'previewing', preview: null, stateToken: null, force: false, failure: null };
    case 'forceChanged':
      return state.preview?.stale ? { ...state, force: action.force } : state;
    case 'importRequested':
      return canImport(state) ? { ...state, status: 'importing', failure: null } : state;
  }

  if (action.selection !== state.selection) return state;

  switch (action.type) {
    case 'fileRead':
      return { ...state, file: action.file };
    case 'previewSucceeded':
      return state.status === 'previewing'
        ? {
            ...state,
            status: 'ready',
            preview: action.preview,
            stateToken: action.preview.state_token,
            force: false,
          }
        : state;
    case 'importSucceeded':
      return state.status === 'importing'
        ? { ...state, status: 'imported', preview: action.result, stateToken: null, force: false }
        : state;
    case 'importRefused':
      if (state.status !== 'importing' || !state.preview) return state;
      // An old file: the preview still holds, but replacing newer numbers needs the force box.
      if (action.code === 'superseded') {
        return {
          ...state,
          status: 'ready',
          preview: { ...state.preview, stale: true },
          force: false,
          failure: { message: action.message, errors: [] },
        };
      }
      // "state_changed", or a refusal we do not know: the preview is outdated and cannot be forced.
      return outdated(state, {
        message: 'The data changed after this preview, so nothing was imported. Preview the file again.',
        errors: [],
      });
    case 'failed':
      // A preview that led to a failure is no longer trusted; a new one is required.
      return outdated(state, action.failure);
  }
}

export function toFailure(error: unknown, duringImport: boolean): Failure {
  const apiError = error instanceof Error ? (error as Partial<ApiError> & Error) : null;
  let message = apiError?.message ?? 'Something went wrong.';
  const status = apiError?.status ?? null;
  if (duringImport && (status === null || status >= 500)) {
    message +=
      ' We cannot tell whether the file was imported. Preview it again: if it says nothing would change, it was imported.';
  }
  return { message, errors: apiError?.errors ?? [] };
}

export function changedMetrics(day: PreviewDay): Metric[] {
  const { before, after } = day;
  if (!before) return [...METRICS];
  return METRICS.filter((metric) => before[metric] !== after[metric]);
}

/** Describes a day from its totals only; equal totals do not prove equal rows per code. */
export function dayStatus(day: PreviewDay): 'new' | 'changed' | 'same-totals' {
  if (!day.before) return 'new';
  return changedMetrics(day).length > 0 || day.removed_codes.length > 0 ? 'changed' : 'same-totals';
}

export function rangeError(from: string, to: string): string | null {
  if (!from && !to) return null;
  if (!from || !to) return 'Fill in both dates, or leave both empty.';
  // ISO dates compare correctly as text, so no timezone is involved.
  return from > to ? 'The "from" date is after the "to" date.' : null;
}

/** Up to this many days everything is shown at once; longer lists are grouped and paged. */
export const PAGE_DAYS = 7;

export interface PreviewSummary {
  /** Days whose totals change or that lose tracking codes: the ones to look at first. */
  changed: PreviewDay[];
  added: PreviewDay[];
  sameTotals: PreviewDay[];
  removedCodes: string[];
  unassignedCodes: string[];
}

const distinct = (codes: string[]) => [...new Set(codes)].sort();

export function summarize(days: PreviewDay[]): PreviewSummary {
  const summary: PreviewSummary = {
    changed: [],
    added: [],
    sameTotals: [],
    removedCodes: distinct(days.flatMap((day) => day.removed_codes)),
    unassignedCodes: distinct(days.flatMap((day) => day.unassigned_codes)),
  };
  for (const day of days) {
    const status = dayStatus(day);
    (status === 'changed' ? summary.changed : status === 'new' ? summary.added : summary.sameTotals).push(day);
  }
  return summary;
}

/** Keeps one copy of each error text, without ever losing a line number. */
export function errorView({ message, errors }: Failure): Failure {
  const items = errors.filter((error) => error.line !== null || error.message !== message);
  const repeated = items.some((error) => error.message === message);
  return { message: repeated ? 'The file was not accepted.' : message, errors: items };
}
