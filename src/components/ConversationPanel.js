import { Button, Notice, PanelBody, RadioControl, TextareaControl } from '@wordpress/components';
import { useDispatch, useSelect, select as dataSelect } from '@wordpress/data';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { parse, serialize } from '@wordpress/blocks';
import apiFetch from '@wordpress/api-fetch';
import References from './References';
import LibraryPanel from './library/LibraryPanel';
import { sha256 } from '../conversation/sha256';

const BASE = '/taipb/v1/conversations';

function errorText(error) {
    return (error && error.message) || 'Something went wrong.';
}

/** The blocks a scope covers right now, and their markup. Selection is whatever is selected at the time of asking. */
function scopeBlocks(scope) {
    const editor = dataSelect('core/block-editor');
    if (scope === 'selection') {
        const ids = editor.getSelectedBlockClientIds();
        return { ids, blocks: ids.map((id) => editor.getBlock(id)).filter(Boolean) };
    }
    const blocks = editor.getBlocks();
    return { ids: blocks.map((b) => b.clientId), blocks };
}

function scopeMarkup(scope) {
    return serialize(scopeBlocks(scope).blocks);
}

export default function ConversationPanel({ postId, postType }) {
    const [view, setView] = useState(null);
    const [text, setText] = useState('');
    const [scope, setScope] = useState('page');
    const [busy, setBusy] = useState(false);
    const [refBusy, setRefBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [appliedDigest, setAppliedDigest] = useState('');
    const [fresh, setFresh] = useState(null); // null = not checked, true/false = the scope still matches the proposal's base
    const loadedFor = useRef(null);
    const liveUuid = useRef(null); // the conversation's uuid even while the first one is still being created
    const sentIds = useRef(null); // client ids of the blocks the last turn was about (lost on reload; the hash still guards)

    const selectedIds = useSelect((select) => (select('core/block-editor')?.getSelectedBlockClientIds?.() || []).join(','), []);
    const selectedCount = selectedIds ? selectedIds.split(',').length : 0;
    // A new array whenever any block changes, so a manual edit is noticed straight away.
    const blocksNow = useSelect((select) => select('core/block-editor')?.getBlocks?.(), []);
    const { replaceBlocks, insertBlocks } = useDispatch('core/block-editor');

    // Resume the newest conversation linked to this page, if there is one.
    const resume = useCallback(async () => {
        try {
            const data = await apiFetch({ path: BASE + '?post_id=' + postId });
            const mine = data.conversations.find((c) => c.post_id === postId);
            if (mine) {
                setView(await apiFetch({ path: BASE + '/' + mine.uuid }));
                sentIds.current = null;
            }
        } catch (e) {
            if (!e || e.code !== 'taipb_conversations_off') {
                setError(errorText(e));
            }
        }
    }, [postId]);

    useEffect(() => {
        if (postType === 'page' && postId && loadedFor.current !== postId) {
            loadedFor.current = postId;
            resume();
        }
    }, [postId, postType, resume]);

    const proposal = view && view.proposal && view.proposal.mode === 'editor' ? view.proposal : null;

    // Is the part of the page the proposal was written for still exactly what the model saw? Results of older checks are discarded.
    const sequence = useRef(0);
    const check = useCallback(async () => {
        const mine = ++sequence.current;
        if (!proposal) {
            setFresh(null);
            return null;
        }
        const now = await sha256(scopeMarkup(proposal.scope));
        const same = now === proposal.base_hash;
        if (mine === sequence.current) {
            setFresh(same);
            if (same) {
                setAppliedDigest(''); // after Undo the proposal fits again and can be applied again
            }
        }
        return same;
    }, [proposal]);

    useEffect(() => {
        const timer = setTimeout(check, 250); // not on every keystroke
        return () => clearTimeout(timer);
    }, [check, selectedIds, blocksNow]);

    if (postType !== 'page') {
        return (
            <PanelBody title="Conversation" initialOpen={false}>
                <p>Conversations work on pages.</p>
            </PanelBody>
        );
    }

    const start = async () => {
        setError('');
        setNotice('');
        try {
            setView(await apiFetch({ path: BASE, method: 'POST', data: { post_id: postId } }));
            sentIds.current = null;
            setAppliedDigest('');
        } catch (e) {
            setError(errorText(e));
        }
    };

    const reload = async (uuid) => {
        try {
            const next = await apiFetch({ path: BASE + '/' + uuid });
            setView((prev) => {
                if (!prev || !prev.proposal || !next.proposal || prev.proposal.digest !== next.proposal.digest) {
                    sentIds.current = null; // a proposal written elsewhere is not tied to the blocks this tab sent
                }
                return next;
            });
        } catch (e) {
            // keep what is on screen; the error is shown below
        }
    };

    const send = async () => {
        if (!text.trim() || busy) {
            return;
        }
        if (scope === 'selection' && scopeBlocks('selection').blocks.length === 0) {
            setError('Select the blocks you want changed first, or choose Whole page.');
            return;
        }
        setBusy(true);
        setError('');
        setNotice('');
        let current = view;
        try {
            if (!current) {
                current = await apiFetch({ path: BASE, method: 'POST', data: { post_id: postId } });
                setView(current);
            }
            const sent = scopeBlocks(scope);
            const next = await apiFetch({
                path: BASE + '/' + current.uuid + '/turn',
                method: 'POST',
                data: { message: text, revision: current.revision, scope, content: serialize(sent.blocks) },
            });
            setView(next);
            // Clear what was sent, but keep anything added to the box while the turn was running (e.g. from the library).
            const sentText = text;
            setText((prev) => (prev === sentText ? '' : prev.startsWith(sentText) ? prev.slice(sentText.length).replace(/^\s+/, '') : prev));
            // A question leaves the earlier proposal as it was: it is still tied to the blocks it was written for, and its applied state stands.
            if (!(next.messages.length && next.messages[next.messages.length - 1].kind === 'question')) {
                sentIds.current = sent.ids;
                setAppliedDigest('');
            }
        } catch (e) {
            setError(errorText(e));
            if (current && e && ['taipb_conversation_stale', 'taipb_conversation_too_large', 'taipb_conversation_input'].includes(e.code)) {
                await reload(current.uuid); // the server's revision may have moved
            }
        } finally {
            setBusy(false);
        }
    };

    const apply = async () => {
        setError('');
        setNotice('');
        if (!proposal || !proposal.validation.valid) {
            return;
        }
        // Re-check at the moment of applying: a manual edit since the proposal was made must not be overwritten.
        if (!(await check())) {
            setError('The page changed since this proposal was prepared. Ask again so it is based on the current content.');
            return;
        }
        const { ids } = scopeBlocks(proposal.scope);
        if (proposal.scope === 'selection' && !sentIds.current) {
            setError('After a reload the original blocks cannot be confirmed. Select them and ask again so the proposal is tied to them.');
            return;
        }
        if (sentIds.current && (ids.length !== sentIds.current.length || ids.some((id, i) => id !== sentIds.current[i]))) {
            setError('These are not the blocks the proposal was written for (identical blocks elsewhere do not count). Select the original blocks, or ask again.');
            return;
        }
        const blocks = parse(proposal.markup).filter((b) => b.name !== 'core/freeform' || (b.attributes && b.attributes.content && b.attributes.content.trim()));
        const invalid = (list) => list.some((b) => b.isValid === false || invalid(b.innerBlocks || []));
        if (blocks.length === 0 || invalid(blocks)) {
            setError('The proposal could not be turned into valid blocks. Nothing was changed.');
            return;
        }
        if (ids.length > 0) {
            replaceBlocks(ids, blocks);
        } else {
            insertBlocks(blocks);
        }
        // The editor refuses a block that cannot be placed where it is (parent/ancestor rules) without raising an error: confirm it took effect.
        const editor = dataSelect('core/block-editor');
        const landed = blocks.every((b) => !!editor.getBlock(b.clientId)) && ids.every((id) => !editor.getBlock(id));
        if (!landed) {
            setError('The editor did not accept these blocks in this position, so nothing was changed. Select a larger area, or ask again.');
            return;
        }
        setAppliedDigest(proposal.digest);
        setNotice('Applied to the editor. Use Undo to take it back, and save the page when you are happy with it.');
    };

    if (view) {
        liveUuid.current = view.uuid;
    }
    const ensure = async () => {
        const made = await apiFetch({ path: BASE, method: 'POST', data: { post_id: postId } });
        liveUuid.current = made.uuid;
        setView(made);
        return made;
    };

    const applied = proposal && appliedDigest === proposal.digest;
    const errors = proposal ? proposal.validation.errors || [] : [];
    const warnings = proposal ? proposal.validation.warnings || [] : [];

    // The library only writes into the message box; the person reads it, edits it and sends it.
    const seedMessage = (t) => {
        setText((prev) => (prev.trim() ? prev.replace(/\s+$/, '') + '\n' : '') + t);
        setNotice('Added to your message below. Edit it, then send.');
        setTimeout(() => {
            const box = document.querySelector('.taipb-conv-message textarea');
            if (box) {
                box.focus();
            }
        }, 0);
    };

    return (
        <>
        <PanelBody title="Conversation" initialOpen={true}>
            {!view && <p>Describe the change you want. Nothing changes until you review and apply a proposal.</p>}
            <References view={view} onView={setView} onReload={() => liveUuid.current && reload(liveUuid.current)} onBusy={setRefBusy} ensure={ensure} disabled={busy} />
            {view && view.messages.length > 0 && (
                <ol className="taipb-conv-messages" aria-label="Messages">
                    {view.messages.map((m, i) => (
                        <li key={i} className={'taipb-conv-msg taipb-conv-' + m.role + (m.kind === 'question' ? ' taipb-conv-question' : '')}>
                            <strong>{m.role === 'user' ? 'You' : (m.kind === 'question' ? 'Assistant asks' : 'Assistant')}</strong>
                            <pre>{m.kind === 'question' ? m.content.replace(/^QUESTION:\s*/, '') : m.content}</pre>
                        </li>
                    ))}
                </ol>
            )}
            {proposal && !applied && (
                <div className="taipb-conv-proposal">
                    <strong>Proposal</strong> ({proposal.scope === 'page' ? 'whole page' : 'selected blocks'})
                    <p className={proposal.validation.valid ? 'taipb-conv-ok' : 'taipb-conv-bad'}>
                        {proposal.validation.valid ? 'Passed validation.' : 'Did not pass validation.'}
                    </p>
                    {errors.length > 0 && <ul className="taipb-conv-bad">{errors.map((e, i) => <li key={i}>{String(e)}</li>)}</ul>}
                    {warnings.length > 0 && <ul className="taipb-conv-warn">{warnings.map((e, i) => <li key={i}>{String(e)}</li>)}</ul>}
                    <p>Blocks: {(proposal.blocks || []).join(', ') || 'none'}</p>
                    <details>
                        <summary>Block markup (text)</summary>
                        <pre className="taipb-conv-markup">{proposal.markup}</pre>
                    </details>
                    {fresh === false && (
                        <Notice status="warning" isDismissible={false}>
                            The page changed since this was prepared. Ask again to get a proposal for the current content.
                        </Notice>
                    )}
                    <Button variant="primary" onClick={apply} disabled={!proposal.validation.valid || fresh === false || busy}>
                        Apply to the editor
                    </Button>
                </div>
            )}
            {notice && <Notice status="success" isDismissible={false}>{notice}</Notice>}
            {error && <Notice status="error" isDismissible={false}>{error}</Notice>}
            <RadioControl
                label="Apply to"
                selected={scope}
                options={[
                    { label: 'Whole page', value: 'page' },
                    { label: selectedCount > 0 ? 'Selected blocks (' + selectedCount + ')' : 'Selected blocks (none selected)', value: 'selection', disabled: selectedCount === 0 },
                ]}
                onChange={setScope}
            />
            <TextareaControl className="taipb-conv-message" label="Message" value={text} onChange={setText} rows={4} disabled={busy} maxLength={6000} />
            <Button variant="primary" onClick={send} disabled={busy || refBusy || !text.trim()} isBusy={busy}>
                {busy ? 'Waiting for a proposal…' : 'Send'}
            </Button>
            <span className="screen-reader-text" role="status" aria-live="polite">{busy ? 'Waiting for a proposal' : ''}</span>
            {view && (
                <Button variant="link" onClick={start} disabled={busy || refBusy} style={{ marginLeft: 12 }}>New conversation</Button>
            )}
        </PanelBody>
        <LibraryPanel postId={postId} onAsk={seedMessage} />
        </>
    );
}
