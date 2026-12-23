import { useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

const BASE = '/taipb/v1/conversations';

function errorText(error) {
    return (error && error.message) || 'Something went wrong.';
}

const SCOPE_LABEL = { page: 'Whole page', section: 'Section', asset: 'Image to place' };

/**
 * Design references of a conversation (Figma frames and images). `ensure`, when given, creates the conversation first (the block editor makes
 * its conversation on first use) and returns it.
 */
export default function References({ view, onView, onReload, onBusy, disabled, ensure }) {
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
    const lastUuid = useRef(view ? view.uuid : null);
    // Another conversation (not the first one being created) must not inherit this one's half-made choices.
    useEffect(() => {
        const now = view ? view.uuid : null;
        if (lastUuid.current && now && now !== lastUuid.current) {
            setChoices(null);
            setSections(null);
            setSection('');
            setPage('');
            setConflict(null);
            setError('');
            setStatus('');
            setUrl('');
            setLabel('');
            setAttachment('');
        }
        lastUuid.current = now || lastUuid.current;
    }, [view && view.uuid]); // eslint-disable-line react-hooks/exhaustive-deps
    const refs = (view && view.references) || [];
    const locked = disabled || !!(view && (view.applied || view.applying));

    const send = async (data) => {
        setBusy(true);
        onBusy(true);
        setDoing(data.action);
        setError('');
        setStatus('');
        try {
            const current = view || (ensure ? await ensure() : null);
            if (!current) {
                return false;
            }
            const next = await apiFetch({ path: BASE + '/' + current.uuid + '/references', method: 'POST', data: { revision: current.revision, ...data } });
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
            if (e && (e.code === 'taipb_conversation_stale' || e.code === 'taipb_image_failed')) {
                onReload(); // the conversation moved on (a failed reading is also recorded): show it as it is now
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

    // A frame, section or choice made for one kind or scope must never carry over to another.
    const resetChoice = () => {
        setChoices(null);
        setSections(null);
        setSection('');
        setPage('');
        setConflict(null);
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
                        {r.sent && <p className="taipb-muted">Sent to the model provider: {r.sent.what === 'image-bytes' ? 'the image (' + r.sent.bytes + ' bytes) once, ' + r.sent.when : (r.sent.what === 'attachment-reference' ? 'its id, label (or title) and alt text ' : 'derived text ') + r.sent.when + ' (' + r.sent.messages + ' so far)'}.</p>}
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
            {((view && view.disclosures) || []).length > 0 && (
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
                    <label>Type <select value={kind} onChange={(e) => { setKind(e.target.value); setScope('page'); resetChoice(); }}><option value="figma">Figma frame</option><option value="image">Image</option></select></label>{' '}
                    <label>Used as <select value={scope} onChange={(e) => { setScope(e.target.value); resetChoice(); }}>{scopes.map((s) => <option key={s} value={s}>{SCOPE_LABEL[s]}</option>)}</select></label>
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
