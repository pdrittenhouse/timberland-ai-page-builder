import { useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { n, errorText } from './shared';
import './library.css';

export default function BlockLibrary({ onAsk, postId = 0, compact = false }) {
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
        const q = 'search=' + encodeURIComponent(term) + '&category=' + encodeURIComponent(category) + '&page=' + page + (postId ? '&post_id=' + postId : '');
        apiFetch({ path: '/taipb/v1/blocks/library?' + q })
            .then((d) => { if (mine === latest.current) { setData(d); setCategories(d.categories); } })
            .catch((e) => mine === latest.current && setError(errorText(e)));
    }, [term, category, page, postId]);

    const show = async (row) => {
        const mine = ++detailRef.current;
        setOpen(row);
        setDetail(null);
        setFields(null);
        setDetailError('');
        setFieldsError('');
        setTimeout(() => headingRef.current && headingRef.current.focus(), 0);
        const [d, f] = await Promise.allSettled([
            apiFetch({ path: '/taipb/v1/blocks/library/item?name=' + encodeURIComponent(row.name) + (postId ? '&post_id=' + postId : '') }),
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
        <div className={'taipb-library' + (compact ? ' is-compact' : '')}>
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
