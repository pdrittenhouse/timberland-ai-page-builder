import { createRoot, useCallback, useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import './dashboard.css';

const BASE = '/taipb/v1/conversations';

function newRequestId() {
    if (window.crypto && window.crypto.randomUUID) {
        return window.crypto.randomUUID();
    }
    // Version 4 UUID without randomUUID (non-secure contexts).
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
        const r = (window.crypto.getRandomValues(new Uint8Array(1))[0] & 15);
        return (c === 'x' ? r : (r & 3) | 8).toString(16);
    });
}

function errorText(error) {
    return (error && error.message) || 'Something went wrong.';
}

function Proposal({ view, onApply, applying, applyError, reviewed, setReviewed }) {
    const p = view.proposal;
    if (!p) {
        return null;
    }
    const errors = (p.validation && p.validation.errors) || [];
    const warnings = (p.validation && p.validation.warnings) || [];
    return (
        <section className="taipb-proposal" aria-label="Proposal">
            <h2>Proposal</h2>
            <p><strong>{p.title}</strong> · {p.target ? 'Updates draft #' + p.target : 'Creates a new draft page'}</p>
            <p className={p.validation && p.validation.valid ? 'taipb-ok' : 'taipb-bad'}>
                {p.validation && p.validation.valid ? 'Passed validation.' : 'Did not pass validation.'}
            </p>
            {p.stale && <p className="taipb-bad">The page or site changed since this proposal was made. Ask for a fresh one.</p>}
            {errors.length > 0 && <ul className="taipb-errors">{errors.map((e, i) => <li key={i}>{String(e)}</li>)}</ul>}
            {warnings.length > 0 && <ul className="taipb-warnings">{warnings.map((e, i) => <li key={i}>{String(e)}</li>)}</ul>}
            <p>Blocks: {(p.blocks || []).join(', ') || 'none'}</p>
            <details>
                <summary>Block markup (shown as text, never rendered)</summary>
                <pre className="taipb-markup">{p.markup}</pre>
            </details>
            {!view.applied && (
                <div className="taipb-apply">
                    <label>
                        <input type="checkbox" checked={reviewed} onChange={(e) => setReviewed(e.target.checked)} />
                        {' '}I reviewed this proposal and want a draft created from it.
                    </label>
                    <button
                        type="button"
                        className="button button-primary"
                        disabled={!reviewed || applying || !p.digest || !(p.validation && p.validation.valid)}
                        onClick={onApply}
                    >
                        {applying ? 'Creating draft…' : 'Create draft'}
                    </button>
                    {applyError && <p className="taipb-bad" role="alert">{applyError}</p>}
                </div>
            )}
        </section>
    );
}

function Conversation({ uuid, onChanged, onDeleted }) {
    const [view, setView] = useState(null);
    const [text, setText] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [applying, setApplying] = useState(false);
    const [applyError, setApplyError] = useState('');
    const [reviewed, setReviewed] = useState(false);
    const [requestId, setRequestId] = useState(null);

    const load = useCallback(async () => {
        setError('');
        try {
            setView(await apiFetch({ path: BASE + '/' + uuid }));
        } catch (e) {
            setView(null);
            setError(errorText(e));
        }
    }, [uuid]);

    useEffect(() => {
        setView(null);
        setReviewed(false);
        setRequestId(null);
        setApplyError('');
        load();
    }, [load]);

    const send = async () => {
        if (!text.trim() || busy || !view) {
            return;
        }
        setBusy(true);
        setError('');
        try {
            const next = await apiFetch({
                path: BASE + '/' + uuid + '/turn',
                method: 'POST',
                data: { message: text, revision: view.revision },
            });
            setView(next);
            setText('');
            setReviewed(false);
            setRequestId(null);
            onChanged();
        } catch (e) {
            setError(errorText(e));
            if (e && (e.code === 'taipb_conversation_stale' || e.code === 'taipb_conversation_input')) {
                load();
            }
        } finally {
            setBusy(false);
        }
    };

    const apply = async () => {
        if (!view || !view.proposal) {
            return;
        }
        // The same id is reused for retries of this proposal, so a retry can never create a second draft.
        const id = requestId || newRequestId();
        setRequestId(id);
        setApplying(true);
        setApplyError('');
        try {
            const next = await apiFetch({
                path: BASE + '/' + uuid + '/apply',
                method: 'POST',
                data: { request_id: id, digest: view.proposal.digest, revision: view.revision },
            });
            setView(next);
            onChanged();
        } catch (e) {
            setApplyError(errorText(e));
            if (e && e.code !== 'taipb_apply_uncertain') {
                // Anything but an uncertain result is a definite answer: the next attempt is a new operation.
                setRequestId(null);
            }
        } finally {
            setApplying(false);
        }
    };

    const remove = async () => {
        // eslint-disable-next-line no-alert
        if (!window.confirm('Delete this conversation? This cannot be undone.')) {
            return;
        }
        try {
            await apiFetch({ path: BASE + '/' + uuid, method: 'DELETE' });
            onDeleted();
        } catch (e) {
            setError(errorText(e));
        }
    };

    if (!view) {
        return <div className="taipb-pane">{error ? <p className="taipb-bad" role="alert">{error}</p> : <p>Loading…</p>}</div>;
    }
    const done = view.applied;
    return (
        <div className="taipb-pane">
            <header className="taipb-pane-head">
                <h2>{view.title || 'New conversation'}</h2>
                <button type="button" className="button-link-delete" onClick={remove}>Delete</button>
            </header>
            <ol className="taipb-messages" aria-label="Messages">
                {view.messages.map((m, i) => (
                    <li key={i} className={'taipb-msg taipb-' + m.role}>
                        <strong>{m.role === 'user' ? 'You' : 'Assistant'}</strong>
                        <pre>{m.content}</pre>
                    </li>
                ))}
            </ol>
            {done && (
                <p className="taipb-ok" role="status">
                    Draft created. {view.edit_url ? <a href={view.edit_url}>Open the draft</a> : 'Open it from Pages.'}
                </p>
            )}
            {view.applying && !done && (
                <p className="taipb-bad" role="alert">An earlier attempt to create a draft did not finish. Press Create draft to retry it.</p>
            )}
            <Proposal
                view={view}
                onApply={() => {
                    if (view.applying && !requestId) {
                        setRequestId(view.applying.request_id);
                    }
                    apply();
                }}
                applying={applying}
                applyError={applyError}
                reviewed={reviewed}
                setReviewed={setReviewed}
            />
            {!done && !view.applying && (
                <div className="taipb-composer">
                    <label htmlFor="taipb-message">Message</label>
                    <textarea
                        id="taipb-message"
                        rows="4"
                        value={text}
                        maxLength={20000}
                        onChange={(e) => setText(e.target.value)}
                        disabled={busy}
                    />
                    <button type="button" className="button button-primary" onClick={send} disabled={busy || !text.trim()}>
                        {busy ? 'Waiting for a proposal…' : 'Send'}
                    </button>
                </div>
            )}
            {error && <p className="taipb-bad" role="alert">{error}</p>}
        </div>
    );
}

function App() {
    const [items, setItems] = useState(null);
    const [page, setPage] = useState(1);
    const [more, setMore] = useState(false);
    const [active, setActive] = useState(null);
    const [error, setError] = useState('');

    const refresh = useCallback(async (p = page) => {
        try {
            const data = await apiFetch({ path: BASE + '?page=' + p });
            setItems(data.conversations);
            setMore(data.has_more);
            setError('');
        } catch (e) {
            setItems([]);
            setError(errorText(e));
        }
    }, [page]);

    useEffect(() => {
        refresh(page);
    }, [page, refresh]);

    const create = async () => {
        try {
            const c = await apiFetch({ path: BASE, method: 'POST', data: {} });
            setActive(c.uuid);
            setPage(1);
            refresh(1);
        } catch (e) {
            setError(errorText(e));
        }
    };

    return (
        <div className="taipb-dashboard">
            <aside className="taipb-list">
                <button type="button" className="button button-primary" onClick={create}>New conversation</button>
                {error && <p className="taipb-bad" role="alert">{error}</p>}
                {items === null && <p>Loading…</p>}
                {items && items.length === 0 && !error && <p>No conversations yet.</p>}
                <ul aria-label="Conversations">
                    {(items || []).map((c) => (
                        <li key={c.uuid}>
                            <button
                                type="button"
                                className={'taipb-item' + (c.uuid === active ? ' is-active' : '')}
                                onClick={() => setActive(c.uuid)}
                            >
                                <span>{c.title || 'New conversation'}</span>
                                <small>{new Date(c.updated_at * 1000).toLocaleString()}{c.has_proposal ? ' · proposal' : ''}</small>
                            </button>
                        </li>
                    ))}
                </ul>
                <div className="taipb-paging">
                    <button type="button" className="button" disabled={page <= 1} onClick={() => setPage(page - 1)}>Newer</button>
                    <button type="button" className="button" disabled={!more} onClick={() => setPage(page + 1)}>Older</button>
                </div>
            </aside>
            <main className="taipb-main">
                {active ? (
                    <Conversation
                        key={active}
                        uuid={active}
                        onChanged={() => refresh(page)}
                        onDeleted={() => {
                            setActive(null);
                            refresh(page);
                        }}
                    />
                ) : (
                    <p>Select a conversation or start a new one. Nothing is saved to your site until you review a proposal and create a draft.</p>
                )}
            </main>
        </div>
    );
}

const root = document.getElementById('taipb-dashboard-root');
if (root) {
    createRoot(root).render(<App />);
}
