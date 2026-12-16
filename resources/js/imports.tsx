import { StrictMode, useMemo, useState } from 'react';
import type { ChangeEvent, JSX } from 'react';
import { createRoot } from 'react-dom/client';

type PreviewAction = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';
type FilterAction = 'all' | PreviewAction;

type PreviewRow = {
    line: number;
    action: PreviewAction;
    reason: string;
    values: Record<string, string | null>;
};

type PreviewSummary = Record<PreviewAction, number>;

type PreviewPayload = {
    rows: PreviewRow[];
    summary: PreviewSummary;
};

type ApplyPayload = {
    result: {
        created: number;
        updated: number;
        unchanged: number;
        skipped: number;
        conflicts: number;
    };
};

const pageSize = 25;

const actionLabels: Record<PreviewAction, string> = {
    create: 'Create',
    update: 'Update',
    unchanged: 'Unchanged',
    skip: 'Skip',
    conflict: 'Conflict',
};

const actionStyles: Record<PreviewAction, string> = {
    create: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-400/10 dark:text-emerald-300 dark:ring-emerald-400/20',
    update: 'bg-blue-50 text-blue-700 ring-blue-600/20 dark:bg-blue-400/10 dark:text-blue-300 dark:ring-blue-400/20',
    unchanged: 'bg-slate-100 text-slate-600 ring-slate-500/20 dark:bg-slate-800 dark:text-slate-300 dark:ring-slate-400/20',
    skip: 'bg-amber-50 text-amber-800 ring-amber-600/20 dark:bg-amber-400/10 dark:text-amber-300 dark:ring-amber-400/20',
    conflict: 'bg-rose-50 text-rose-700 ring-rose-600/20 dark:bg-rose-400/10 dark:text-rose-300 dark:ring-rose-400/20',
};

const summaryCards: { action: PreviewAction; caption: string }[] = [
    { action: 'create', caption: 'New enrolments' },
    { action: 'update', caption: 'Changed records' },
    { action: 'unchanged', caption: 'Already in sync' },
    { action: 'skip', caption: 'Skipped rows' },
    { action: 'conflict', caption: 'Conflicts' },
];

const importSteps: [string, string, string][] = [
    ['01', 'Upload a CSV', 'Choose a SIS export with the required enrolment columns.'],
    ['02', 'Review the preview', 'Inspect creates, updates, skips, and conflicts before applying.'],
    ['03', 'Apply safely', 'Changes are applied transactionally; records are never deleted.'],
];

function getErrorMessage(payload: unknown): string | null {
    if (
        typeof payload === 'object'
        && payload !== null
        && 'message' in payload
        && typeof payload.message === 'string'
    ) {
        return payload.message;
    }

    if (
        typeof payload === 'object'
        && payload !== null
        && 'errors' in payload
        && typeof payload.errors === 'object'
        && payload.errors !== null
    ) {
        const firstError = Object.values(payload.errors)[0];

        if (Array.isArray(firstError) && typeof firstError[0] === 'string') {
            return firstError[0];
        }
    }

    return null;
}

async function postFile<T>(url: string, file: File): Promise<T> {
    const formData = new FormData();
    formData.append('file', file);

    const response = await fetch(url, {
        method: 'POST',
        headers: { Accept: 'application/json' },
        body: formData,
    });

    if (!response.ok) {
        let payload: unknown = null;

        try {
            payload = await response.json();
        } catch {
            // The server may return a non-JSON error for infrastructure failures.
        }

        throw new Error(getErrorMessage(payload) ?? `Request failed (${response.status}).`);
    }

    return response.json() as Promise<T>;
}

function formatFileSize(bytes: number): string {
    if (bytes < 1024 * 1024) {
        return `${Math.max(1, Math.round(bytes / 1024))} KB`;
    }

    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

function App(): JSX.Element {
    const [file, setFile] = useState<File | null>(null);
    const [preview, setPreview] = useState<PreviewPayload | null>(null);
    const [result, setResult] = useState<ApplyPayload['result'] | null>(null);
    const [filter, setFilter] = useState<FilterAction>('all');
    const [page, setPage] = useState(1);
    const [busy, setBusy] = useState<'preview' | 'apply' | 'download' | null>(null);
    const [error, setError] = useState<string | null>(null);

    const filteredRows = useMemo(
        () => preview?.rows.filter((row) => filter === 'all' || row.action === filter) ?? [],
        [filter, preview],
    );
    const pageCount = Math.max(1, Math.ceil(filteredRows.length / pageSize));
    const visibleRows = filteredRows.slice((page - 1) * pageSize, page * pageSize);
    const hasRejects = (preview?.summary.skip ?? 0) + (preview?.summary.conflict ?? 0) > 0;

    function selectFile(event: ChangeEvent<HTMLInputElement>): void {
        const selectedFile = event.currentTarget.files?.[0] ?? null;

        if (selectedFile !== null && selectedFile.size > 64 * 1024 * 1024) {
            setFile(null);
            setPreview(null);
            setResult(null);
            setError('This file exceeds the 64 MB upload limit.');

            return;
        }

        setFile(selectedFile);
        setPreview(null);
        setResult(null);
        setFilter('all');
        setPage(1);
        setError(null);
    }

    async function previewFile(): Promise<void> {
        if (file === null) {
            return;
        }

        setBusy('preview');
        setError(null);
        setResult(null);

        try {
            const response = await postFile<PreviewPayload>('/api/imports/preview', file);
            setPreview(response);
            setPage(1);
        } catch (caughtError) {
            setPreview(null);
            setError(caughtError instanceof Error ? caughtError.message : 'Unable to preview this CSV file.');
        } finally {
            setBusy(null);
        }
    }

    async function applyImport(): Promise<void> {
        if (file === null || preview === null) {
            return;
        }

        setBusy('apply');
        setError(null);

        try {
            const response = await postFile<ApplyPayload>('/api/imports/apply', file);
            setResult(response.result);
        } catch (caughtError) {
            setError(caughtError instanceof Error ? caughtError.message : 'Unable to apply this import.');
        } finally {
            setBusy(null);
        }
    }

    async function downloadRejects(): Promise<void> {
        if (file === null || preview === null || !hasRejects) {
            return;
        }

        setBusy('download');
        setError(null);

        try {
            const formData = new FormData();
            formData.append('file', file);

            const response = await fetch('/api/imports/rejects', {
                method: 'POST',
                headers: { Accept: 'text/csv, application/json' },
                body: formData,
            });

            if (!response.ok) {
                let payload: unknown = null;

                try {
                    payload = await response.json();
                } catch {
                    // The server may return a non-JSON error for infrastructure failures.
                }

                throw new Error(getErrorMessage(payload) ?? `Download failed (${response.status}).`);
            }

            const downloadUrl = URL.createObjectURL(await response.blob());
            const link = document.createElement('a');
            link.href = downloadUrl;
            link.download = 'rejects.csv';
            link.click();
            URL.revokeObjectURL(downloadUrl);
        } catch (caughtError) {
            setError(caughtError instanceof Error ? caughtError.message : 'Unable to download rejected rows.');
        } finally {
            setBusy(null);
        }
    }

    return (
        <main className="min-h-screen">
            <header className="border-b border-slate-200 bg-white/80 dark:border-slate-800 dark:bg-slate-900/80">
                <div className="mx-auto flex max-w-7xl items-center justify-between gap-4 px-4 py-4 sm:px-6 lg:px-8">
                    <a className="flex items-center gap-3" href="/" aria-label="Enrolment Sync home">
                        <span className="flex size-10 items-center justify-center rounded-xl bg-indigo-600 text-lg font-bold text-white shadow-sm shadow-indigo-600/20">
                            E
                        </span>
                        <span>
                            <span className="block text-sm font-semibold tracking-tight text-slate-950 dark:text-white">Enrolment Sync</span>
                            <span className="block text-xs text-slate-500 dark:text-slate-400">SIS to Moodle</span>
                        </span>
                    </a>
                    <span className="hidden items-center rounded-full bg-slate-100 px-3 py-1.5 text-xs font-medium text-slate-600 sm:inline-flex dark:bg-slate-800 dark:text-slate-300">
                        CSV import workspace
                    </span>
                </div>
            </header>

            <div className="mx-auto max-w-7xl px-4 py-8 sm:px-6 sm:py-12 lg:px-8">
                <div className="mb-8 max-w-3xl">
                    <p className="text-sm font-semibold text-indigo-600 dark:text-indigo-400">CSV IMPORT</p>
                    <h1 className="mt-2 text-3xl font-semibold tracking-tight text-slate-950 sm:text-4xl dark:text-white">
                        Keep enrolments in sync.
                    </h1>
                    <p className="mt-3 text-base leading-7 text-slate-600 dark:text-slate-300">
                        Upload a SIS export to preview changes before they reach Moodle. Existing records are retained;
                        enrolments missing from a clean import are marked as absent.
                    </p>
                </div>

                <section className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7 dark:border-slate-800 dark:bg-slate-900">
                    <div className="flex flex-col gap-6 lg:flex-row lg:items-center lg:justify-between">
                        <div className="flex items-start gap-4">
                            <span className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-indigo-50 text-indigo-700 dark:bg-indigo-400/10 dark:text-indigo-300">
                                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" className="size-5">
                                    <path d="M12 16V4m0 0L7.5 8.5M12 4l4.5 4.5M5 14v4a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-4" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" />
                                </svg>
                            </span>
                            <div>
                                <h2 className="text-base font-semibold text-slate-950 dark:text-white">Choose an enrolment CSV</h2>
                                <p className="mt-1 text-sm leading-6 text-slate-500 dark:text-slate-400">
                                    Required columns are checked automatically. Maximum file size: 64 MB.
                                </p>
                                {file !== null && (
                                    <p className="mt-3 text-sm font-medium text-slate-700 dark:text-slate-200">
                                        {file.name} <span className="font-normal text-slate-500">· {formatFileSize(file.size)}</span>
                                    </p>
                                )}
                            </div>
                        </div>

                        <div className="flex flex-col gap-3 sm:flex-row">
                            <label className="inline-flex cursor-pointer items-center justify-center rounded-lg border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 shadow-sm transition hover:bg-slate-50 focus-within:ring-2 focus-within:ring-indigo-500 focus-within:ring-offset-2 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:bg-slate-800">
                                Browse files
                                <input
                                    className="sr-only"
                                    type="file"
                                    accept=".csv,text/csv"
                                    onChange={selectFile}
                                    aria-label="Choose a CSV file"
                                />
                            </label>
                            <button
                                className="inline-flex items-center justify-center gap-2 rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-500 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 disabled:cursor-not-allowed disabled:bg-slate-300 dark:disabled:bg-slate-700"
                                type="button"
                                onClick={previewFile}
                                disabled={file === null || busy !== null}
                            >
                                {busy === 'preview' && <span className="size-4 animate-spin rounded-full border-2 border-white/40 border-t-white" />}
                                {busy === 'preview' ? 'Preparing preview…' : 'Preview import'}
                            </button>
                        </div>
                    </div>
                    <p className="mt-5 border-t border-slate-100 pt-4 text-xs leading-5 text-slate-500 dark:border-slate-800 dark:text-slate-400">
                        Dates are interpreted in Pacific/Auckland time. Invalid rows are skipped and included in the rejects download.
                    </p>
                </section>

                {error !== null && (
                    <div className="mt-6 flex items-start gap-3 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200" role="alert">
                        <span className="font-bold" aria-hidden="true">!</span>
                        <p>{error}</p>
                    </div>
                )}

                {preview !== null && (
                    <>
                        <section className="mt-8" aria-label="Import preview summary">
                            <div className="mb-4 flex flex-wrap items-end justify-between gap-3">
                                <div>
                                    <h2 className="text-lg font-semibold text-slate-950 dark:text-white">Preview results</h2>
                                    <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">
                                        {preview.rows.length.toLocaleString()} data {preview.rows.length === 1 ? 'row' : 'rows'} analyzed
                                    </p>
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    <button
                                        className="rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-sm font-semibold text-slate-700 shadow-sm transition hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:bg-slate-800"
                                        type="button"
                                        onClick={downloadRejects}
                                        disabled={!hasRejects || busy !== null}
                                    >
                                        {busy === 'download' ? 'Preparing CSV…' : 'Download rejects.csv'}
                                    </button>
                                    <button
                                        className="rounded-lg bg-emerald-600 px-3.5 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-500 disabled:cursor-not-allowed disabled:opacity-50"
                                        type="button"
                                        onClick={applyImport}
                                        disabled={busy !== null || result !== null}
                                    >
                                        {busy === 'apply' ? 'Applying…' : result !== null ? 'Import applied' : 'Apply import'}
                                    </button>
                                </div>
                            </div>

                            {result !== null && (
                                <div className="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200" role="status">
                                    Import complete: {result.created.toLocaleString()} created, {result.updated.toLocaleString()} updated,
                                    {' '}{result.unchanged.toLocaleString()} unchanged, {result.skipped.toLocaleString()} skipped,
                                    {' '}{result.conflicts.toLocaleString()} conflicts.
                                </div>
                            )}

                            <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                                {summaryCards.map(({ action, caption }) => (
                                    <div key={action} className="rounded-xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900">
                                        <div className="flex items-center justify-between gap-2">
                                            <span className={`inline-flex rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset ${actionStyles[action]}`}>
                                                {actionLabels[action]}
                                            </span>
                                            <span className="text-lg font-semibold tabular-nums text-slate-950 dark:text-white">
                                                {preview.summary[action].toLocaleString()}
                                            </span>
                                        </div>
                                        <p className="mt-3 text-xs text-slate-500 dark:text-slate-400">{caption}</p>
                                    </div>
                                ))}
                            </div>
                        </section>

                        <section className="mt-6 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900" aria-label="Import rows">
                            <div className="flex flex-col gap-3 border-b border-slate-200 px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6 dark:border-slate-800">
                                <div>
                                    <h2 className="text-sm font-semibold text-slate-950 dark:text-white">Row details</h2>
                                    <p className="mt-1 text-xs text-slate-500 dark:text-slate-400">
                                        Showing {filteredRows.length === 0 ? 0 : (page - 1) * pageSize + 1}–{Math.min(page * pageSize, filteredRows.length)} of {filteredRows.length.toLocaleString()}
                                    </p>
                                </div>
                                <label className="flex items-center gap-2 text-sm text-slate-600 dark:text-slate-300">
                                    Filter
                                    <select
                                        className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-800 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/20 dark:border-slate-700 dark:bg-slate-950 dark:text-slate-100"
                                        value={filter}
                                        onChange={(event) => {
                                            setFilter(event.currentTarget.value as FilterAction);
                                            setPage(1);
                                        }}
                                    >
                                        <option value="all">All actions</option>
                                        {summaryCards.map(({ action }) => (
                                            <option key={action} value={action}>
                                                {actionLabels[action]}
                                            </option>
                                        ))}
                                    </select>
                                </label>
                            </div>

                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[840px] divide-y divide-slate-200 text-left text-sm dark:divide-slate-800">
                                    <thead className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500 dark:bg-slate-950/60 dark:text-slate-400">
                                        <tr>
                                            <th className="px-4 py-3 sm:px-6" scope="col">Row</th>
                                            <th className="px-4 py-3" scope="col">Enrolment</th>
                                            <th className="px-4 py-3" scope="col">Course</th>
                                            <th className="px-4 py-3" scope="col">Action</th>
                                            <th className="px-4 py-3" scope="col">Reason</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                        {visibleRows.map((row) => (
                                            <tr key={row.line} className="hover:bg-slate-50/80 dark:hover:bg-slate-800/40">
                                                <td className="px-4 py-3.5 font-mono text-xs tabular-nums text-slate-500 sm:px-6">{row.line}</td>
                                                <td className="px-4 py-3.5">
                                                    <span className="block font-medium text-slate-800 dark:text-slate-100">{row.values.email ?? '—'}</span>
                                                    <span className="mt-0.5 block text-xs text-slate-500 dark:text-slate-400">
                                                        {[row.values.first_name, row.values.last_name].filter(Boolean).join(' ') || 'Name not provided'}
                                                        {row.values.role ? ` · ${row.values.role}` : ''}
                                                    </span>
                                                </td>
                                                <td className="px-4 py-3.5 font-mono text-xs text-slate-600 dark:text-slate-300">{row.values.course_code ?? '—'}</td>
                                                <td className="px-4 py-3.5">
                                                    <span className={`inline-flex rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset ${actionStyles[row.action]}`}>
                                                        {actionLabels[row.action]}
                                                    </span>
                                                </td>
                                                <td className="px-4 py-3.5 text-slate-600 dark:text-slate-300">{row.reason}</td>
                                            </tr>
                                        ))}
                                        {visibleRows.length === 0 && (
                                            <tr>
                                                <td className="px-6 py-10 text-center text-sm text-slate-500" colSpan={5}>
                                                    No rows match this filter.
                                                </td>
                                            </tr>
                                        )}
                                    </tbody>
                                </table>
                            </div>

                            <div className="flex items-center justify-between border-t border-slate-200 px-4 py-3 sm:px-6 dark:border-slate-800">
                                <button
                                    className="rounded-md px-3 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-40 dark:text-slate-300 dark:hover:bg-slate-800"
                                    type="button"
                                    onClick={() => setPage((currentPage) => Math.max(1, currentPage - 1))}
                                    disabled={page <= 1}
                                >
                                    Previous
                                </button>
                                <span className="text-xs tabular-nums text-slate-500 dark:text-slate-400">
                                    Page {page} of {pageCount}
                                </span>
                                <button
                                    className="rounded-md px-3 py-2 text-sm font-medium text-slate-600 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-40 dark:text-slate-300 dark:hover:bg-slate-800"
                                    type="button"
                                    onClick={() => setPage((currentPage) => Math.min(pageCount, currentPage + 1))}
                                    disabled={page >= pageCount}
                                >
                                    Next
                                </button>
                            </div>
                        </section>
                    </>
                )}

                {preview === null && (
                    <section className="mt-8 grid gap-4 sm:grid-cols-3" aria-label="Import steps">
                        {importSteps.map(([step, title, description]) => (
                            <div key={step} className="flex gap-3 rounded-xl border border-slate-200/80 bg-white/70 p-4 dark:border-slate-800 dark:bg-slate-900/50">
                                <span className="font-mono text-xs font-semibold text-indigo-600 dark:text-indigo-400">{step}</span>
                                <div>
                                    <h2 className="text-sm font-semibold text-slate-800 dark:text-slate-100">{title}</h2>
                                    <p className="mt-1 text-xs leading-5 text-slate-500 dark:text-slate-400">{description}</p>
                                </div>
                            </div>
                        ))}
                    </section>
                )}
            </div>
        </main>
    );
}

const rootElement = document.getElementById('app');

if (rootElement !== null) {
    createRoot(rootElement).render(
        <StrictMode>
            <App />
        </StrictMode>,
    );
}
