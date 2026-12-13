import { useReducer, useRef, type ChangeEvent, type ReactNode } from 'react';
import { ApiError, applyImport, METRIC_LABELS, METRICS, previewImport, type Preview, type PreviewDay } from './api';
import { ErrorMessage } from './ErrorMessage';
import { snapshot } from './files';
import { formatZar } from './money';
import { Group, Paged, TableScroll } from './Paged';
import {
  canImport,
  changedMetrics,
  dayStatus,
  importReducer,
  initialState,
  PAGE_DAYS,
  shouldForce,
  summarize,
  toFailure,
} from './state';

interface Props {
  onImported: (firstDay: string | undefined) => void;
}

export function ImportSection({ onImported }: Props) {
  const [state, dispatch] = useReducer(importReducer, initialState);
  const selection = useRef(0);
  const { status, preview, failure, file } = state;

  async function runPreview(chosen: File, id: number) {
    try {
      dispatch({ type: 'previewSucceeded', selection: id, preview: await previewImport(chosen) });
    } catch (error) {
      dispatch({ type: 'failed', selection: id, failure: toFailure(error, false) });
    }
  }

  async function chooseFile(event: ChangeEvent<HTMLInputElement>) {
    const input = event.currentTarget;
    const picked = input.files?.[0];
    const id = ++selection.current;
    if (!picked) {
      dispatch({ type: 'cleared', selection: id });
      return;
    }
    dispatch({ type: 'selected', selection: id, fileName: picked.name });

    let copy: File;
    try {
      copy = await snapshot(picked);
    } catch {
      dispatch({ type: 'failed', selection: id, failure: { message: 'Could not read the file.', errors: [] } });
      return;
    } finally {
      // Lets the same file be chosen again after it has been corrected.
      input.value = '';
    }
    if (selection.current !== id) return;
    dispatch({ type: 'fileRead', selection: id, file: copy });
    await runPreview(copy, id);
  }

  function previewAgain() {
    if (!file) return;
    dispatch({ type: 'previewRequested' });
    void runPreview(file, state.selection);
  }

  async function confirmImport() {
    const token = state.stateToken;
    if (!file || token === null || !canImport(state)) return;
    const id = state.selection;
    dispatch({ type: 'importRequested' });
    try {
      const result = await applyImport(file, token, shouldForce(state));
      dispatch({ type: 'importSucceeded', selection: id, result });
      onImported(result.days[0]?.day);
    } catch (error) {
      if (error instanceof ApiError && error.status === 409) {
        dispatch({ type: 'importRefused', selection: id, code: error.code, message: error.message });
        // Someone else changed the data, so anything shown below must be reloaded.
        onImported(undefined);
      } else {
        dispatch({ type: 'failed', selection: id, failure: toFailure(error, true) });
        // The write may have happened, so anything shown below must be reloaded.
        onImported(undefined);
      }
    }
  }

  const busy = status === 'previewing' || status === 'importing';

  return (
    <section aria-labelledby="import-heading">
      <h2 id="import-heading">1. Import a partner file</h2>
      <p>Choose the Northbank CSV. You will see what would change before anything is saved.</p>

      <label className="field">
        <span>Northbank CSV file</span>
        <input type="file" accept=".csv,text/csv" onChange={chooseFile} disabled={status === 'importing'} />
      </label>
      {state.fileName && (
        <p>
          Selected file: <strong>{state.fileName}</strong>
        </p>
      )}

      <p role="status" className="status">
        {status === 'previewing' && 'Checking the file...'}
        {status === 'importing' && 'Importing...'}
      </p>

      {failure && <ErrorMessage failure={failure} />}
      {status === 'failed' && file && (
        <button type="button" onClick={previewAgain}>
          Preview again
        </button>
      )}

      {preview && (
        <Outcome preview={preview} imported={status === 'imported'}>
          {status !== 'imported' && !preview.unchanged && (
            <div className="confirm">
              {preview.stale && (
                <label className="check">
                  <input
                    type="checkbox"
                    checked={state.force}
                    disabled={busy}
                    onChange={(event) => dispatch({ type: 'forceChanged', force: event.currentTarget.checked })}
                  />
                  <span>I understand this is an old file. Replace the newer numbers with it anyway.</span>
                </label>
              )}
              <button
                type="button"
                className="primary"
                onClick={() => void confirmImport()}
                disabled={!canImport(state)}
              >
                {preview.stale ? 'Force import' : 'Import'}
              </button>
            </div>
          )}
        </Outcome>
      )}
    </section>
  );
}

function Outcome({ preview, imported, children }: { preview: Preview; imported: boolean; children: ReactNode }) {
  const summary = summarize(preview.days);
  const few = preview.days.length <= PAGE_DAYS;
  const days = (list: PreviewDay[]) => (
    <Paged items={list} size={PAGE_DAYS}>
      {(shown) =>
        shown.map((day) => <DayChange key={day.day} day={day} imported={imported} unchanged={preview.unchanged} />)
      }
    </Paged>
  );

  return (
    <>
      {imported && !preview.unchanged && (
        <div className="notice notice-ok" role="status">
          <strong>Import complete.</strong> The days below have been saved.
        </div>
      )}
      {preview.unchanged && (
        <div className="notice notice-ok" role="status">
          <strong>Nothing to import.</strong> The dashboard already matches this file.
        </div>
      )}
      {preview.stale && !imported && (
        <div className="notice notice-warning" role="alert">
          <strong>This looks like an old file.</strong> It was imported before, and the numbers for these days have
          changed since. Importing it would put the old numbers back.
        </div>
      )}
      <dl className="summary">
        <Count label="Days in file" value={preview.days.length} />
        <Count label="New days" value={summary.added.length} />
        <Count label="Changed days" value={summary.changed.length} />
        <Count label="Same totals" value={summary.sameTotals.length} />
        <Count label="Removed codes" value={summary.removedCodes.length} />
        <Count label="Unknown codes" value={summary.unassignedCodes.length} />
      </dl>
      <CodeList title={imported ? 'Tracking codes removed' : 'Tracking codes that will be removed'} codes={summary.removedCodes} />
      <CodeList title="Unknown tracking codes (not linked to any campaign)" codes={summary.unassignedCodes} />
      {children}
      {few ? (
        days(preview.days)
      ) : (
        <>
          {summary.changed.length > 0 && (
            <Group title={`Changed days (${summary.changed.length})`} open>
              {days(summary.changed)}
            </Group>
          )}
          {summary.added.length > 0 && <Group title={`New days (${summary.added.length})`}>{days(summary.added)}</Group>}
          {summary.sameTotals.length > 0 && (
            <Group title={`Days with the same totals (${summary.sameTotals.length})`}>{days(summary.sameTotals)}</Group>
          )}
        </>
      )}
    </>
  );
}

function Count({ label, value }: { label: string; value: number }) {
  return (
    <div>
      <dt>{label}</dt>
      <dd>{value}</dd>
    </div>
  );
}

function CodeList({ title, codes }: { title: string; codes: string[] }) {
  if (codes.length === 0) return null;
  return (
    <div className="notice notice-warning">
      <strong>{title}:</strong>{' '}
      <Paged items={codes} size={30}>
        {(shown) => <span>{shown.join(', ')}</span>}
      </Paged>
    </div>
  );
}

const STATUS_LABELS = { new: 'New day', changed: 'Changes', 'same-totals': 'Same totals' };

function DayChange({ day, imported, unchanged }: { day: PreviewDay; imported: boolean; unchanged: boolean }) {
  const changed = changedMetrics(day);
  const kind = dayStatus(day);
  const show = (metric: (typeof METRICS)[number], value: number) =>
    metric === 'commission_minor' ? formatZar(value) : value;

  return (
    <div className="day">
      <TableScroll>
        <table>
          <caption>
            {day.day} <span className={`badge badge-${kind}`}>{unchanged ? 'No change' : STATUS_LABELS[kind]}</span>
          </caption>
          <thead>
            <tr>
              <th scope="col">Measure</th>
              <th scope="col" className="number">
                {imported ? 'Was' : 'Now'}
              </th>
              <th scope="col" className="number">
                {imported ? 'Saved' : 'After import'}
              </th>
            </tr>
          </thead>
          <tbody>
            {METRICS.map((metric) => {
              const isChanged = day.before !== null && changed.includes(metric);
              return (
                <tr key={metric} className={isChanged ? 'changed' : undefined}>
                  <th scope="row">{METRIC_LABELS[metric]}</th>
                  <td className="number">{day.before ? show(metric, day.before[metric]) : 'no data'}</td>
                  <td className="number">
                    {show(metric, day.after[metric])}
                    {isChanged && <span className="tag">changed</span>}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </TableScroll>
      <CodeList title={imported ? 'Tracking codes removed' : 'Tracking codes that will be removed'} codes={day.removed_codes} />
      <CodeList title="Unknown tracking codes (not linked to any campaign)" codes={day.unassigned_codes} />
    </div>
  );
}
