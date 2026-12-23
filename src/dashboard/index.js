import { createRoot, useCallback, useEffect, useRef, useState } from '@wordpress/element';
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
            {p.mode === 'editor' && (
                <p>This proposal belongs to a page. Apply it in the block editor{view.edit_url ? <> (<a href={view.edit_url}>open the page</a>)</> : ''}.</p>
            )}
            {!view.applied && p.mode !== 'editor' && (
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
                    <span className="screen-reader-text" role="status" aria-live="polite">{applying ? 'Creating draft' : ''}</span>
                    {applyError && <p className="taipb-bad" role="alert">{applyError}</p>}
                </div>
            )}
        </section>
    );
}

const SCOPE_LABEL = { page: 'Whole page', section: 'Section', asset: 'Image to place' };

function References({ view, onView, onReload, onBusy, disabled }) {
    const [kind, setKind] = useState('figma');
    const [scope, setScope] = useState('page');
    const [url, setUrl] = useState('');
    const [label, setLabel] = useState('');
    const [attachment, setAttachment] = useState('');
    const [choices, setChoices] = useState(null);
    const [page, setPage] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [conflict, setConflict] = useState(null);
    const [sections, setSections] = useState(null);
    const [section, setSection] = useState('');
    const [status, setStatus] = useState('');
    const [doing, setDoing] = useState('');
    const headRef = useRef(null);
    const refs = view.references || [];
    const locked = disabled || !!view.applied || !!view.applying;

    const send = async (data) => {
        setBusy(true);
        onBusy(true);
        setDoing(data.action);
        setError('');
        setStatus('');
        try {
            const next = await apiFetch({ path: BASE + '/' + view.uuid + '/references', method: 'POST', data: { revision: view.revision, ...data } });
            onView(next);
            setConflict(null);
            setChoices(null);
            setSections(null);
            setSection('');
            setPage('');
            if (data.action === 'add' || data.action === 'replace') {
                setUrl('');
                setLabel('');
                setAttachment('');
            }
            setStatus({ add: 'Reference added.', replace: 'Reference replaced.', remove: 'Reference removed.', refresh: 'Read again from Figma.' }[data.action]);
            setTimeout(() => headRef.current && headRef.current.focus(), 0);
            return true;
        } catch (e) {
            if (e && e.code === 'taipb_conversation_stale') {
                onReload(); // the conversation moved on: show it as it is now, then let the person try again
            }
            if (e && e.code === 'taipb_reference_conflict') {
                setConflict({ data, message: errorText(e), id: e.data && e.data.conflicts_with });
            } else if (e && e.code === 'taipb_reference_choose' && e.data && e.data.candidates) {
                setChoices(e.data.candidates);
                setError(errorText(e));
            } else if (e && e.code === 'taipb_reference_choose' && e.data && e.data.sections) {
                setSections(e.data.sections);
                if (e.data.page) {
                    setPage(e.data.page);
                }
                setError(errorText(e));
            } else {
                setError(errorText(e));
            }
            return false;
        } finally {
            setBusy(false);
            onBusy(false);
            setDoing('');
        }
    };

    const spec = () => ({
        action: 'add', kind, scope, label,
        ...(kind === 'figma' ? { url, ...(page ? { page } : {}), ...(section ? { section } : {}) } : { attachment_id: parseInt(attachment, 10) || 0 }),
    });
    const pick = () => {
        const frame = window.wp.media({ title: 'Choose an image', multiple: false, library: { type: 'image' } });
        frame.on('select', () => setAttachment(String(frame.state().get('selection').first().toJSON().id)));
        frame.open();
    };
    const remove = (ref) => {
        // eslint-disable-next-line no-alert
        if (window.confirm('Remove this reference? The conversation keeps its messages.')) {
            send({ action: 'remove', id: ref.id });
        }
    };
    const scopes = kind === 'figma' ? ['page', 'section'] : ['page', 'section', 'asset'];

    return (
        <section className="taipb-refs" aria-labelledby="taipb-refs-h">
            <h3 id="taipb-refs-h" ref={headRef} tabIndex={-1}>Design references</h3>
            <p className="screen-reader-text" role="status" aria-live="polite">{status}</p>
            {refs.length === 0 && <p className="taipb-muted">None. Add a Figma frame or an image to keep it across every message.</p>}
            <ul>
                {refs.map((r) => (
                    <li key={r.id} className="taipb-ref">
                        <strong>{r.kind === 'figma' ? 'Figma' : 'Image'}</strong> · {SCOPE_LABEL[r.scope]}{r.scope === 'section' ? ': ' + r.label : r.label ? ' · ' + r.label : ''}
                        <p className="taipb-muted">{r.limits}</p>
                        {r.sent && <p className="taipb-muted">Sent to the model provider: {r.sent.what === 'image-bytes' ? 'the image (' + r.sent.bytes + ' bytes) once, ' + r.sent.when : (r.sent.what === 'attachment-reference' ? 'its id, title and alt text ' : 'derived text ') + r.sent.when + ' (' + r.sent.messages + ' so far)'}.</p>}
                        {r.figma && <p className="taipb-muted">Frame {r.figma.node}, read {r.figma.fetched_at ? new Date(r.figma.fetched_at * 1000).toLocaleString() : 'at an unknown time'}{r.figma.from_cache ? ' (saved reading)' : ''}.</p>}
                        {!locked && (
                            <>
                                {r.kind === 'figma' && <button type="button" className="button-link" disabled={busy} onClick={() => send({ action: 'refresh', id: r.id })}>Read it again from Figma</button>}
                                {' '}<button type="button" className="button-link-delete" disabled={busy} onClick={() => remove(r)}>Remove</button>
                            </>
                        )}
                    </li>
                ))}
            </ul>
            {(view.disclosures || []).length > 0 && (
                <p className="taipb-muted">Images read by the provider in this conversation: {view.disclosures.length} (including any that failed after being sent).</p>
            )}
            {conflict && (
                <div role="alert" className="taipb-bad">
                    <p>{conflict.message}</p>
                    <button type="button" className="button" disabled={busy} onClick={() => send({ ...conflict.data, action: 'replace', id: conflict.id })}>{busy && doing === 'replace' ? 'Replacing…' : 'Replace it'}</button>{' '}
                    <button type="button" className="button" disabled={busy} onClick={() => setConflict(null)}>Keep it and cancel</button>
                </div>
            )}
            {!locked && (
                <fieldset disabled={busy}>
                    <legend>Add a reference</legend>
                    <label>Type <select value={kind} onChange={(e) => { setKind(e.target.value); setScope('page'); setChoices(null); }}><option value="figma">Figma frame</option><option value="image">Image</option></select></label>{' '}
                    <label>Used as <select value={scope} onChange={(e) => setScope(e.target.value)}>{scopes.map((s) => <option key={s} value={s}>{SCOPE_LABEL[s]}</option>)}</select></label>
                    {scope === 'section' && <label> Which section <input type="text" value={label} maxLength={80} onChange={(e) => setLabel(e.target.value)} /></label>}
                    {kind === 'figma' ? (
                        <p><label>Figma link <input type="url" value={url} onChange={(e) => { setUrl(e.target.value); setChoices(null); setSections(null); setPage(''); setSection(''); }} placeholder="https://www.figma.com/design/…?node-id=…" /></label></p>
                    ) : (
                        <p>
                            <label>Media library image ID <input type="number" min="1" value={attachment} onChange={(e) => setAttachment(e.target.value)} /></label>
                            {window.wp && window.wp.media && <button type="button" className="button" onClick={pick}>Choose from library</button>}
                        </p>
                    )}
                    {choices && (
                        <p><label>This link holds several designs. Choose one <select value={page} onChange={(e) => setPage(e.target.value)}><option value="">Choose…</option>{choices.map((c) => <option key={c.id} value={c.id}>{c.name || c.id} ({c.width}×{c.height})</option>)}</select></label></p>
                    )}
                    {sections && (
                        <p><label>Which section of the frame <select value={section} onChange={(e) => setSection(e.target.value)}><option value="">Choose…</option>{sections.map((s) => <option key={s.node} value={s.node}>{s.intent || s.node}</option>)}</select></label></p>
                    )}
                    {kind === 'image' && scope !== 'asset' && <p className="taipb-muted">The image is sent to your model provider once to be read. Later messages carry the reading, not the image.</p>}
                    {kind === 'figma' && <p className="taipb-muted">Text and structure extracted from Figma are sent to your model provider with each message. Not the Figma file.</p>}
                    <button type="button" className="button" disabled={busy || (kind === 'figma' ? !url : !attachment) || (choices && !page) || (sections && !section)} onClick={() => send(spec())}>{busy && doing === 'add' ? 'Adding…' : 'Add reference'}</button>
                </fieldset>
            )}
            {error && <p className="taipb-bad" role="alert">{error}</p>}
        </section>
    );
}

function Conversation({ uuid, initialText = '', onChanged, onDeleted }) {
    const [view, setView] = useState(null);
    const [text, setText] = useState(initialText);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [applying, setApplying] = useState(false);
    const [applyError, setApplyError] = useState('');
    const [reviewed, setReviewed] = useState(false);
    const [requestId, setRequestId] = useState(null);
    const [refBusy, setRefBusy] = useState(false);
    const headingRef = useRef(null);
    const inFlight = useRef(false);
    const doneRef = useRef(null);

    const load = useCallback(async (keepOnError = false) => {
        setError('');
        try {
            const next = await apiFetch({ path: BASE + '/' + uuid });
            setView((prev) => {
                // A proposal the person has not seen can never inherit an earlier "reviewed" tick.
                if (!prev || !prev.proposal || !next.proposal || prev.proposal.digest !== next.proposal.digest) {
                    setReviewed(false);
                }
                return next;
            });
        } catch (e) {
            if (!keepOnError) {
                setView(null);
            }
            setError(errorText(e));
        }
    }, [uuid]);

    useEffect(() => {
        if (view && headingRef.current && !view.messages.length) {
            headingRef.current.focus(); // a new conversation starts with focus on its heading
        }
    }, [view === null]); // eslint-disable-line react-hooks/exhaustive-deps

    useEffect(() => {
        setView(null);
        setReviewed(false);
        setRequestId(null);
        setApplyError('');
        load();
    }, [load]);

    const send = async () => {
        if (!text.trim() || busy || refBusy || !view) {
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
        if (!view || !view.proposal || inFlight.current) {
            return;
        }
        inFlight.current = true;
        // A claim left by an unfinished attempt is retried with ITS id; otherwise the id is kept for retries of this proposal.
        const id = (view.applying && view.applying.request_id) || requestId || newRequestId();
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
            setTimeout(() => doneRef.current && doneRef.current.focus(), 0);
        } catch (e) {
            setApplyError(errorText(e));
            if (!(e && e.code === 'taipb_apply_uncertain')) {
                // A definite answer: the next attempt is a new operation.
                setRequestId(null);
            }
            if (e && e.code) {
                // Pick up the server's current revision, digest and claim instead of retrying on stale state.
                await load(true);
            }
        } finally {
            inFlight.current = false;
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
                <h2 ref={headingRef} tabIndex={-1}>{view.title || 'New conversation'}</h2>
                <button type="button" className="button-link-delete" onClick={remove} disabled={busy || applying}>Delete</button>
            </header>
            <References view={view} onView={setView} onReload={() => load(true)} onBusy={setRefBusy} disabled={busy || applying} />
            <ol className="taipb-messages" aria-label="Messages">
                {view.messages.map((m, i) => (
                    <li key={i} className={'taipb-msg taipb-' + m.role}>
                        <strong>{m.role === 'user' ? 'You' : 'Assistant'}</strong>
                        <pre>{m.content}</pre>
                    </li>
                ))}
            </ol>
            {done && (
                <p className="taipb-ok" role="status" ref={doneRef} tabIndex={-1}>
                    Draft created. {view.edit_url ? <a href={view.edit_url}>Open the draft</a> : 'Open it from Pages.'}
                </p>
            )}
            {view.applying && !done && (
                <p className="taipb-bad" role="alert">An earlier attempt to create a draft did not finish. Press Create draft to retry it.</p>
            )}
            <Proposal
                view={view}
                onApply={apply}
                applying={applying}
                applyError={applyError}
                reviewed={reviewed}
                setReviewed={setReviewed}
            />
            {view.post_id > 0 && (
                <p>This conversation belongs to a page. Continue it in the block editor{view.edit_url ? <> (<a href={view.edit_url}>open the page</a>)</> : ''}.</p>
            )}
            {!done && !view.applying && !(view.post_id > 0) && (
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
                    <button type="button" className="button button-primary" onClick={send} disabled={busy || refBusy || !text.trim()}>
                        {busy ? 'Waiting for a proposal…' : 'Send'}
                    </button>
                    <span className="screen-reader-text" role="status" aria-live="polite">{busy ? 'Waiting for a proposal' : ''}</span>
                </div>
            )}
            {error && <p className="taipb-bad" role="alert">{error}</p>}
        </div>
    );
}

function Conversations({ seed, onSeedUsed }) {
    const [initialText, setInitialText] = useState('');
    const [items, setItems] = useState(null);
    const [page, setPage] = useState(1);
    const [more, setMore] = useState(false);
    const [active, setActive] = useState(null);
    const [error, setError] = useState('');

    const latest = useRef(0);
    const refresh = useCallback(async (p = page) => {
        const mine = ++latest.current;
        try {
            const data = await apiFetch({ path: BASE + '?page=' + p });
            if (mine !== latest.current) {
                return; // a newer request is in flight
            }
            setItems(data.conversations);
            setMore(data.has_more);
            setError('');
        } catch (e) {
            if (mine !== latest.current) {
                return;
            }
            setItems([]);
            setError(errorText(e));
        }
    }, [page]);

    useEffect(() => {
        refresh(page);
    }, [page, refresh]);

    const create = async (text = '') => {
        try {
            const c = await apiFetch({ path: BASE, method: 'POST', data: {} });
            setInitialText(typeof text === 'string' ? text : '');
            setActive(c.uuid);
            if (page === 1) {
                refresh(1);
            } else {
                setPage(1); // the page effect refreshes
            }
        } catch (e) {
            setError(errorText(e));
        }
    };

    // A pattern chosen in the library opens a fresh conversation with a starting message the person can edit before sending.
    useEffect(() => {
        if (seed) {
            create(seed);
            onSeedUsed();
        }
    }, [seed]); // eslint-disable-line react-hooks/exhaustive-deps

    return (
        <div className="taipb-dashboard">
            <aside className="taipb-list">
                <button type="button" className="button button-primary" onClick={() => create()}>New conversation</button>
                {error && <p className="taipb-bad" role="alert">{error}</p>}
                {items === null && <p>Loading…</p>}
                {items && items.length === 0 && !error && <p>No conversations yet.</p>}
                <ul aria-label="Conversations">
                    {(items || []).map((c) => (
                        <li key={c.uuid}>
                            <button
                                type="button"
                                className={'taipb-item' + (c.uuid === active ? ' is-active' : '')}
                                aria-current={c.uuid === active ? 'true' : undefined}
                                onClick={() => { setInitialText(""); setActive(c.uuid); }}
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
            <div className="taipb-main">
                {active ? (
                    <Conversation
                        key={active}
                        uuid={active}
                        initialText={initialText}
                        onChanged={() => refresh(page)}
                        onDeleted={() => {
                            setActive(null);
                            refresh(page);
                        }}
                    />
                ) : (
                    <p>Select a conversation or start a new one. Nothing is saved to your site until you review a proposal and create a draft.</p>
                )}
            </div>
        </div>
    );
}

const n = (v) => Number(v).toLocaleString();

function money(currency, v, complete) {
    let text;
    try {
        text = new Intl.NumberFormat(undefined, { style: 'currency', currency, maximumFractionDigits: 4 }).format(v);
    } catch (e) {
        text = currency + ' ' + Number(v).toFixed(4);
    }
    return (complete ? '≈ ' : 'at least ≈ ') + text;
}

function UsageTable({ caption, first, rows, currency }) {
    if (!rows || rows.length === 0) {
        return null;
    }
    return (
        <table className="widefat striped taipb-usage-table">
            <caption>{caption}</caption>
            <thead>
                <tr>
                    <th scope="col">{first.label}</th>
                    <th scope="col">Turns</th>
                    <th scope="col">Calls</th>
                    <th scope="col">Input</th>
                    <th scope="col">Output</th>
                    <th scope="col">Cache read</th>
                    <th scope="col">Cache write</th>
                    <th scope="col">Estimated cost</th>
                </tr>
            </thead>
            <tbody>
                {rows.map((r) => (
                    <tr key={first.key(r)}>
                        <th scope="row">{first.text(r)}</th>
                        <td>{n(r.turns)}</td>
                        <td>{n(r.calls)}</td>
                        <td>{n(r.input_tokens)}</td>
                        <td>{n(r.output_tokens)}</td>
                        <td>{n(r.cache_read_tokens)}</td>
                        <td>{n(r.cache_write_tokens)}</td>
                        <td>{r.rated === false ? 'No rate for this model' : money(currency, r.cost, r.cost_complete)}</td>
                    </tr>
                ))}
            </tbody>
        </table>
    );
}

function Usage() {
    const [days, setDays] = useState(30);
    const [data, setData] = useState(null);
    const [error, setError] = useState('');
    const latest = useRef(0);

    useEffect(() => {
        const mine = ++latest.current;
        setData(null);
        setError('');
        apiFetch({ path: BASE + '/usage?days=' + days })
            .then((d) => {
                if (mine === latest.current) {
                    setData(d);
                    setError('');
                }
            })
            .catch((e) => {
                if (mine === latest.current) {
                    setError(errorText(e));
                }
            });
    }, [days]);

    const t = data && data.totals;
    return (
        <div className="taipb-usage">
            <p>
                <label htmlFor="taipb-usage-days">Period </label>
                <select id="taipb-usage-days" value={days} onChange={(e) => setDays(Number(e.target.value))}>
                    <option value={7}>Last 7 days</option>
                    <option value={30}>Last 30 days</option>
                    <option value={90}>Last 90 days</option>
                    <option value={365}>Last 365 days</option>
                </select>
            </p>
            {error && <p className="taipb-bad" role="alert">{error}</p>}
            {!data && !error && <p>Loading…</p>}
            {data && (
                <div aria-live="polite">
                    <p>
                        {data.scope === 'site' ? 'Whole site, all users.' : 'Your own usage.'} {n(t.turns)} turns, {n(t.calls)} provider calls.
                        {' '}Tokens: {n(t.input_tokens)} input, {n(t.output_tokens)} output, {n(t.cache_read_tokens)} cache read, {n(t.cache_write_tokens)} cache write.
                        {' '}<strong>Estimated cost: {money(data.currency, t.cost, t.cost_complete)}</strong>
                    </p>
                    {t.unknown_figures > 0 && <p className="taipb-warnings">{n(t.unknown_figures)} figure(s) were not reported by the provider and are not counted as zero, so cost may be higher.</p>}
                    {data.truncated && <p className="taipb-warnings">Only the {n(data.conversations_scanned)} most recently active conversations were read; totals are partial.</p>}
                    <UsageTable caption="By model" first={{ label: 'Model', key: (r) => r.model, text: (r) => r.model }} rows={data.by_model} currency={data.currency} />
                    <UsageTable caption="By day (UTC)" first={{ label: 'Day', key: (r) => r.day, text: (r) => r.day }} rows={data.by_day} currency={data.currency} />
                    <UsageTable caption="By user" first={{ label: 'User', key: (r) => r.user, text: (r) => r.name }} rows={data.by_user} currency={data.currency} />
                    <UsageTable caption="Most expensive conversations" first={{ label: 'Conversation', key: (r) => r.uuid, text: (r) => r.title || 'Untitled' }} rows={data.top_conversations} currency={data.currency} />
                    <h3>How to read this</h3>
                    <ul>
                        {data.notes.map((note) => <li key={note}>{note}</li>)}
                        <li>Rates ({data.currency} per million tokens) from: {data.rates.source}, written down {data.rates.effective}.</li>
                    </ul>
                </div>
            )}
        </div>
    );
}

const SOURCE_LABELS = { synced: 'Synced', unsynced: 'Unsynced', registered: 'Registered in code' };

function Library({ onAsk }) {
    const [source, setSource] = useState('all');
    const [search, setSearch] = useState('');
    const [term, setTerm] = useState('');
    const [page, setPage] = useState(1);
    const [data, setData] = useState(null);
    const [error, setError] = useState('');
    const [open, setOpen] = useState(null);
    const [detail, setDetail] = useState(null);
    const [detailError, setDetailError] = useState('');
    const latest = useRef(0);
    const detailRef = useRef(0);
    const headingRef = useRef(null);

    useEffect(() => {
        const mine = ++latest.current;
        setData(null);
        setError('');
        const q = 'source=' + encodeURIComponent(source) + '&search=' + encodeURIComponent(term) + '&page=' + page;
        apiFetch({ path: '/taipb/v1/patterns?' + q })
            .then((d) => mine === latest.current && setData(d))
            .catch((e) => mine === latest.current && setError(errorText(e)));
    }, [source, term, page]);

    const show = async (row) => {
        const mine = ++detailRef.current;
        setOpen(row);
        setDetail(null);
        setDetailError('');
        setTimeout(() => headingRef.current && headingRef.current.focus(), 0);
        try {
            const d = await apiFetch({ path: '/taipb/v1/patterns/item?source=' + encodeURIComponent(row.source) + '&id=' + encodeURIComponent(row.id) });
            if (mine === detailRef.current) {
                setDetail(d);
            }
        } catch (e) {
            if (mine === detailRef.current) {
                setDetailError(errorText(e));
            }
        }
    };

    const ask = (row) => {
        const how = row.source === 'synced'
            ? 'as a reference (a synced pattern, so changes to it affect every page that uses it)'
            : 'as an independent copy I can then edit';
        onAsk('Use the pattern "' + row.title + '" (' + SOURCE_LABELS[row.source].toLowerCase() + ', id ' + row.id + ') ' + how + '. ');
    };

    return (
        <div className="taipb-library">
            <form className="taipb-library-filters" onSubmit={(e) => { e.preventDefault(); setPage(1); setTerm(search.trim()); }} role="search">
                <label htmlFor="taipb-lib-source">Kind </label>
                <select id="taipb-lib-source" value={source} onChange={(e) => { setPage(1); setSource(e.target.value); }}>
                    <option value="all">All patterns</option>
                    <option value="synced">Synced (shared)</option>
                    <option value="unsynced">Unsynced (copied)</option>
                    <option value="registered">Registered in code</option>
                </select>
                <label htmlFor="taipb-lib-search"> Search </label>
                <input id="taipb-lib-search" type="search" value={search} onChange={(e) => setSearch(e.target.value)} />
                <button type="submit" className="button">Search</button>
            </form>
            {error && <p className="taipb-bad" role="alert">{error}</p>}
            {!data && !error && <p>Loading…</p>}
            {data && (
                <div className="taipb-library-body">
                    <p aria-live="polite">{n(data.total)} pattern(s). {data.total === 0 && 'Nothing matched.'}</p>
                    <ul className="taipb-library-list">
                        {data.patterns.map((p) => (
                            <li key={p.source + ':' + p.id}>
                                <button type="button" className={'taipb-item' + (open && open.source === p.source && open.id === p.id ? ' is-active' : '')} aria-current={open && open.source === p.source && open.id === p.id ? 'true' : undefined} onClick={() => show(p)}>
                                    <strong>{p.title || p.id}</strong>
                                    <small>{SOURCE_LABELS[p.source]} · {p.provenance}{p.categories.length ? ' · ' + p.categories.join(', ') : ''}</small>
                                    {p.unavailable_blocks.length > 0 && <small className="taipb-bad">Uses blocks not available on this site</small>}
                                </button>
                            </li>
                        ))}
                    </ul>
                    <div className="taipb-paging">
                        <button type="button" className="button" disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</button>
                        <button type="button" className="button" disabled={!data.has_more} onClick={() => setPage(page + 1)}>Next</button>
                    </div>
                </div>
            )}
            {open && (
                <section className="taipb-library-detail" aria-label="Pattern details">
                    <h3 tabIndex={-1} ref={headingRef}>{open.title || open.id}</h3>
                    <p><strong>{SOURCE_LABELS[open.source]}.</strong> {open.behaviour}</p>
                    {open.description && <p>{open.description}</p>}
                    <p>Blocks: {open.blocks_used.join(', ') || 'none'}</p>
                    {open.unavailable_blocks.length > 0 && <p className="taipb-bad">Not available on this site: {open.unavailable_blocks.join(', ')}. This pattern cannot be used until they are.</p>}
                    {open.usage_notes && <p>Usage notes: {open.usage_notes}</p>}
                    {detailError && <p className="taipb-bad" role="alert">{detailError}</p>}
                    {!detail && !detailError && <p>Loading details…</p>}
                    {detail && detail.usage && (
                        <div>
                            <p>
                                Used in {n(detail.usage.count)} known place(s){detail.usage.complete ? '' : ' or more (the scan stopped at its limit)'}.
                                {detail.usage.other_uses_hidden && ' Some uses are in content you cannot see.'}
                            </p>
                            <ul>
                                {detail.usage.listed.map((u) => <li key={u.id}>{u.edit_url ? <a href={u.edit_url}>{u.title || '#' + u.id}</a> : (u.title || '#' + u.id)} ({u.type}, {u.status})</li>)}
                            </ul>
                            <details>
                                <summary>What this count does not cover</summary>
                                <p>{detail.usage.scanned}</p>
                                <ul>{detail.usage.not_scanned.map((t) => <li key={t}>{t}</li>)}</ul>
                            </details>
                        </div>
                    )}
                    {detail && (
                        <details>
                            <summary>Markup{detail.content_truncated ? ' (cut at the limit)' : ''}</summary>
                            <pre className="taipb-markup">{detail.content}</pre>
                        </details>
                    )}
                    <button type="button" className="button button-primary" disabled={open.unavailable_blocks.length > 0 || !open.inserter} onClick={() => ask(open)}>Ask the assistant to use it</button>
                </section>
            )}
        </div>
    );
}

function BlockLibrary({ onAsk }) {
    const [search, setSearch] = useState('');
    const [term, setTerm] = useState('');
    const [category, setCategory] = useState('');
    const [page, setPage] = useState(1);
    const [data, setData] = useState(null);
    const [error, setError] = useState('');
    const [open, setOpen] = useState(null);
    const [detail, setDetail] = useState(null);
    const [fields, setFields] = useState(null);
    const [detailError, setDetailError] = useState('');
    const [fieldsError, setFieldsError] = useState('');
    const [categories, setCategories] = useState([]);
    const latest = useRef(0);
    const detailRef = useRef(0);
    const headingRef = useRef(null);

    useEffect(() => {
        const mine = ++latest.current;
        setData(null);
        setError('');
        const q = 'search=' + encodeURIComponent(term) + '&category=' + encodeURIComponent(category) + '&page=' + page;
        apiFetch({ path: '/taipb/v1/blocks/library?' + q })
            .then((d) => { if (mine === latest.current) { setData(d); setCategories(d.categories); } })
            .catch((e) => mine === latest.current && setError(errorText(e)));
    }, [term, category, page]);

    const show = async (row) => {
        const mine = ++detailRef.current;
        setOpen(row);
        setDetail(null);
        setFields(null);
        setDetailError('');
        setFieldsError('');
        setTimeout(() => headingRef.current && headingRef.current.focus(), 0);
        const [d, f] = await Promise.allSettled([
            apiFetch({ path: '/taipb/v1/blocks/library/item?name=' + encodeURIComponent(row.name) }),
            apiFetch({ path: '/taipb/v1/blocks/fields?block=' + encodeURIComponent(row.name) + '&limit=40' }),
        ]);
        if (mine !== detailRef.current) {
            return;
        }
        if (d.status === 'fulfilled') {
            setDetail(d.value);
        } else {
            setDetailError(errorText(d.reason));
        }
        if (f.status === 'fulfilled') {
            setFields(f.value);
        } else {
            setFieldsError(errorText(f.reason));
        }
    };

    const tierText = (p) => p.tier + (p.id && p.id !== p.tier ? ' (' + p.id + ')' : '') + (p.overridden ? ', overriding ' + p.registered_in : '');
    const list = fields && fields.contract && Array.isArray(fields.contract.fields) ? fields.contract.fields : [];

    return (
        <div className="taipb-library">
            <form className="taipb-library-filters" onSubmit={(e) => { e.preventDefault(); setPage(1); setTerm(search.trim()); }} role="search">
                <label htmlFor="taipb-blk-cat">Category </label>
                <select id="taipb-blk-cat" value={category} onChange={(e) => { setPage(1); setCategory(e.target.value); }}>
                    <option value="">All</option>
                    {categories.map((c) => <option key={c} value={c}>{c}</option>)}
                </select>
                <label htmlFor="taipb-blk-search"> Search </label>
                <input id="taipb-blk-search" type="search" value={search} onChange={(e) => setSearch(e.target.value)} />
                <button type="submit" className="button">Search</button>
            </form>
            {error && <p className="taipb-bad" role="alert">{error}</p>}
            {!data && !error && <p>Loading…</p>}
            {data && (
                <div className="taipb-library-body">
                    <p aria-live="polite">{n(data.total)} block(s). {data.total === 0 && 'Nothing matched.'}</p>
                    <ul className="taipb-library-list">
                        {data.blocks.map((b) => (
                            <li key={b.name}>
                                <button type="button" className={'taipb-item' + (open && open.name === b.name ? ' is-active' : '')} aria-current={open && open.name === b.name ? 'true' : undefined} onClick={() => show(b)}>
                                    <strong>{b.title}</strong>
                                    <small>{b.name} · {b.is_container ? 'container' : 'leaf'} · {tierText(b.provenance)}</small>
                                </button>
                            </li>
                        ))}
                    </ul>
                    <div className="taipb-paging">
                        <button type="button" className="button" disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</button>
                        <button type="button" className="button" disabled={!data.has_more} onClick={() => setPage(page + 1)}>Next</button>
                    </div>
                </div>
            )}
            {open && (
                <section className="taipb-library-detail" aria-label="Block details">
                    <h3 tabIndex={-1} ref={headingRef}>{open.title}</h3>
                    <p><code>{open.name}</code> — {open.is_container ? 'a container (holds other blocks)' : 'a leaf block'}; {n(open.field_count)} field(s).</p>
                    <p>{open.description}</p>
                    <p>Supplied by: {tierText(open.provenance)}.</p>
                    {open.best_for && <p><strong>Best for:</strong> {open.best_for}</p>}
                    {detailError && <p className="taipb-bad" role="alert">{detailError}</p>}
                    {!detail && !detailError && <p>Loading details…</p>}
                    {detail && (
                        <div>
                            {detail.avoid_when && <p><strong>Avoid when:</strong> {detail.avoid_when}</p>}
                            <p>
                                Placement: {detail.placement.parent.length ? 'only inside ' + detail.placement.parent.join(', ') : 'no required parent'};
                                {' '}{detail.placement.ancestor.length ? 'needs an ancestor of ' + detail.placement.ancestor.join(', ') : 'no required ancestor'};
                                {' '}{detail.placement.allowed_blocks.length ? 'accepts only ' + detail.placement.allowed_blocks.join(', ') : 'accepts any child block'}.
                            </p>
                            {detail.usage_notes && <details><summary>Usage notes</summary><p>{detail.usage_notes}</p></details>}
                            {detail.configuration && <details><summary>Configuration notes</summary><p>{detail.configuration}</p></details>}
                            <details>
                                <summary>Fields ({fieldsError ? 'unavailable' : list.length + ' shown of ' + n(open.field_count)})</summary>
                                {fieldsError && <p className="taipb-bad" role="alert">{fieldsError}</p>}
                                <ul>{list.map((f) => <li key={f.name}><code>{f.name}</code> ({f.type})</li>)}</ul>
                            </details>
                            <p className="taipb-warnings">Preview: {detail.preview.reason}</p>
                        </div>
                    )}
                    <button type="button" className="button button-primary" onClick={() => onAsk('Use the "' + open.title + '" block (' + open.name + ') where it fits. ')}>Ask the assistant about it</button>
                </section>
            )}
        </div>
    );
}

function App() {
    const [view, setView] = useState('conversations');
    const [seed, setSeed] = useState('');
    return (
        <div>
            <div className="taipb-tabs" role="group" aria-label="Dashboard view">
                <button type="button" className={'button' + (view === 'conversations' ? ' button-primary' : '')} aria-pressed={view === 'conversations'} onClick={() => setView('conversations')}>Conversations</button>
                <button type="button" className={'button' + (view === 'usage' ? ' button-primary' : '')} aria-pressed={view === 'usage'} onClick={() => setView('usage')}>Usage</button>
                <button type="button" className={'button' + (view === 'library' ? ' button-primary' : '')} aria-pressed={view === 'library'} onClick={() => setView('library')}>Patterns</button>
                <button type="button" className={'button' + (view === 'blocks' ? ' button-primary' : '')} aria-pressed={view === 'blocks'} onClick={() => setView('blocks')}>Blocks</button>
            </div>
            {view === 'usage' ? <Usage /> : view === 'library' ? <Library onAsk={(t) => { setSeed(t); setView('conversations'); }} /> : view === 'blocks' ? <BlockLibrary onAsk={(t) => { setSeed(t); setView('conversations'); }} /> : <Conversations seed={seed} onSeedUsed={() => setSeed('')} />}
        </div>
    );
}

const root = document.getElementById('taipb-dashboard-root');
if (root) {
    createRoot(root).render(<App />);
}
