import { describe, expect, it } from 'vitest';
import { ApiError, type FilePreview, type PreviewDay } from './api';
import {
  canImport,
  dayStatus,
  errorView,
  summarize,
  importReducer,
  initialState,
  rangeError,
  shouldForce,
  toFailure,
  type ImportAction,
  type ImportState,
} from './state';

const totals = { registrations: 4, first_deposits: 0, commission_minor: 0 };

const day = (overrides: Partial<PreviewDay> = {}): PreviewDay => ({
  day: '2026-06-03',
  before: totals,
  after: totals,
  removed_codes: [],
  unassigned_codes: [],
  ...overrides,
});

const preview = (overrides: Partial<FilePreview> = {}): FilePreview => ({
  file_sha256: 'abc',
  state_token: 'token-1',
  stale: false,
  unchanged: false,
  import_id: null,
  days: [day()],
  ...overrides,
});

const run = (state: ImportState, ...actions: ImportAction[]) => actions.reduce(importReducer, state);

const file = new File(['a'], 'a.csv');

const ready = (overrides: Partial<FilePreview> = {}) =>
  run(
    initialState,
    { type: 'selected', selection: 1, fileName: 'a.csv' },
    { type: 'fileRead', selection: 1, file },
    { type: 'previewSucceeded', selection: 1, preview: preview(overrides) },
  );

describe('import rules', () => {
  it('allows importing a previewed file that changes something', () => {
    expect(canImport(ready())).toBe(true);
  });

  it('does not allow importing before the preview arrives', () => {
    const state = run(initialState, { type: 'selected', selection: 1, fileName: 'a.csv' });
    expect(canImport(state)).toBe(false);
  });

  it('does not allow importing an unchanged file', () => {
    expect(canImport(ready({ unchanged: true }))).toBe(false);
  });

  it('requires the force box for a stale file', () => {
    const stale = ready({ stale: true });
    expect(canImport(stale)).toBe(false);

    const ticked = run(stale, { type: 'forceChanged', force: true });
    expect(canImport(ticked)).toBe(true);
    expect(shouldForce(ticked)).toBe(true);
  });

  it('never forces a file that is not stale', () => {
    const state = run(ready(), { type: 'forceChanged', force: true });
    expect(shouldForce(state)).toBe(false);
  });

  it('drops the preview, force and file as soon as another file is chosen', () => {
    const state = run(
      ready({ stale: true }),
      { type: 'forceChanged', force: true },
      { type: 'selected', selection: 2, fileName: 'b.csv' },
    );
    expect(state.preview).toBeNull();
    expect(state.file).toBeNull();
    expect(state.force).toBe(false);
    expect(canImport(state)).toBe(false);
  });

  it('ignores a late preview of a file that is no longer chosen', () => {
    const state = run(
      initialState,
      { type: 'selected', selection: 1, fileName: 'a.csv' },
      { type: 'selected', selection: 2, fileName: 'b.csv' },
      { type: 'previewSucceeded', selection: 1, preview: preview() },
      { type: 'fileRead', selection: 1, file },
    );
    expect(state.preview).toBeNull();
    expect(state.file).toBeNull();
  });

  it('starts an import only once', () => {
    const importing = run(ready(), { type: 'importRequested' });
    expect(importing.status).toBe('importing');
    expect(canImport(importing)).toBe(false);
  });

  it('keeps the token of the shown preview', () => {
    expect(ready().stateToken).toBe('token-1');
  });

  const refused = (code: string | null) =>
    run(ready(), { type: 'importRequested' }, { type: 'importRefused', selection: 1, code, message: 'refused' });

  it('asks for force when the server says the file is superseded', () => {
    const state = refused('superseded');
    expect(state.preview?.stale).toBe(true);
    expect(canImport(state)).toBe(false);
    expect(canImport(run(state, { type: 'forceChanged', force: true }))).toBe(true);
  });

  it.each(['state_changed', null])('discards the preview, with no force option, on refusal %s', (code) => {
    const state = refused(code);
    expect(state.preview).toBeNull();
    expect(state.stateToken).toBeNull();
    expect(state.failure?.message).toContain('Preview the file again');
    expect(canImport(run(state, { type: 'forceChanged', force: true }))).toBe(false);
  });

  it('uses the new token after previewing again', () => {
    const state = run(
      refused('state_changed'),
      { type: 'previewRequested' },
      { type: 'previewSucceeded', selection: 1, preview: preview({ state_token: 'token-2' }) },
    );
    expect(state.stateToken).toBe('token-2');
    expect(canImport(state)).toBe(true);
  });

  it('requires a new preview after a failed import', () => {
    const state = run(
      ready(),
      { type: 'importRequested' },
      { type: 'failed', selection: 1, failure: { message: 'x', errors: [] } },
    );
    expect(state.preview).toBeNull();
    expect(canImport(state)).toBe(false);
  });
});

describe('toFailure', () => {
  it('says the outcome is unknown when an import gets no answer', () => {
    expect(toFailure(new ApiError('Could not reach the server.', null), true).message).toContain('cannot tell');
  });

  it('keeps validation errors by line', () => {
    const errors = [{ line: 3, message: 'bad date' }];
    expect(toFailure(new ApiError('Invalid file', 422, errors), true)).toEqual({ message: 'Invalid file', errors });
  });
});

describe('dayStatus', () => {
  it('distinguishes new, changed and same totals', () => {
    expect(dayStatus(day({ before: null }))).toBe('new');
    expect(dayStatus(day({ after: { ...totals, registrations: 5 } }))).toBe('changed');
    expect(dayStatus(day({ removed_codes: ['NB-OLD'] }))).toBe('changed');
    expect(dayStatus(day())).toBe('same-totals');
  });
});

describe('rangeError', () => {
  it('accepts no range or a complete, ordered one', () => {
    expect(rangeError('', '')).toBeNull();
    expect(rangeError('2026-06-02', '2026-06-02')).toBeNull();
  });

  it('rejects half a range or a reversed one', () => {
    expect(rangeError('2026-06-02', '')).not.toBeNull();
    expect(rangeError('2026-06-03', '2026-06-02')).not.toBeNull();
  });
});

describe('summarize', () => {
  it('groups days and lists each code once', () => {
    const summary = summarize([
      day({ day: '2026-06-01', before: null, unassigned_codes: ['NB-X'] }),
      day({ day: '2026-06-02', removed_codes: ['NB-OLD'], unassigned_codes: ['NB-X'] }),
      day({ day: '2026-06-03' }),
      day({ day: '2026-06-04', after: { ...totals, registrations: 9 }, removed_codes: ['NB-OLD'] }),
    ]);
    expect(summary.changed.map((d) => d.day)).toEqual(['2026-06-02', '2026-06-04']);
    expect(summary.added).toHaveLength(1);
    expect(summary.sameTotals).toHaveLength(1);
    expect(summary.removedCodes).toEqual(['NB-OLD']);
    expect(summary.unassignedCodes).toEqual(['NB-X']);
  });
});

describe('errorView', () => {
  it('does not repeat the message as a list item', () => {
    const view = errorView({ message: 'Too big', errors: [{ line: null, message: 'Too big' }] });
    expect(view).toEqual({ message: 'Too big', errors: [] });
  });

  it('keeps the line number when a line error repeats the message', () => {
    const errors = [{ line: 3, message: 'bad date' }];
    expect(errorView({ message: 'bad date', errors })).toEqual({ message: 'The file was not accepted.', errors });
  });

  it('leaves different texts alone', () => {
    const failure = { message: 'Invalid file', errors: [{ line: 3, message: 'bad date' }] };
    expect(errorView(failure)).toEqual(failure);
  });
});
