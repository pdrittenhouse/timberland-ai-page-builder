import { useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { n, errorText, SOURCE_LABELS } from './shared';
import './library.css';

export default function PatternLibrary({ onAsk, compact = false }) {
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
        <div className={'taipb-library' + (compact ? ' is-compact' : '')}>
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
