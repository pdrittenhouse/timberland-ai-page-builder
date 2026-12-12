import { Button, CheckboxControl, Notice, PanelBody, SelectControl, TextareaControl, TextControl } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import { STORE_NAME } from '../store';
import { captureHandoffRequest, locatorHash, prepareHandoff, sameDescription, summarizePlan } from '../utils/developmentHandoff.mjs';

export default function DevelopmentHandoffPanel({ postId, postType }) {
    const data = useSelect((select) => {
        const store = select(STORE_NAME), editor = select('core/editor');
        return { captureIssue: store.getHandoffCaptureIssue(), request: store.getHandoffRequest(), meta: store.getGenerationMeta(), prompt: store.getPrompt(),
            decomposition: store.getDecomposition(), planSource: store.getHandoffPlanSource(), blockTree: store.getBlockTree(), figmaUrl: store.getFigmaUrl(),
            figmaMeta: store.getFigmaMeta(), imageNotice: store.getImageFidelityNotice(), visionVerified: store.isImageVisionVerified(), imageReference: store.getHandoffImage(), mode: store.getGenerationMode(),
            busy: store.isGenerating() || store.isMatching() || store.isStructuring() || store.isAssembling() || store.isInspectingFigma(),
            selectedPatterns: store.getSelectedPatterns(), title: editor?.getEditedPostAttribute?.('title') || '', pageUrl: editor?.getCurrentPostLink?.() || '' };
    }, []);
    const { fetchHandoffAnalysis, cancelHandoff, setDeveloperResult } = useDispatch(STORE_NAME);
    const [workflow, setWorkflow] = useState(null), [resultText, setResultText] = useState(''), [workflowNote, setWorkflowNote] = useState('');
    const [sections, setSections] = useState([]);
    const [open, setOpen] = useState(false), [scope, setScope] = useState(''), [target, setTarget] = useState('');
    const [notes, setNotes] = useState([]), [preserve, setPreserve] = useState(''), [prepared, setPrepared] = useState(''), [error, setError] = useState(''), [copy, setCopy] = useState('');
    const preview = useRef(null);
    const hasGaps = Boolean(data.meta?.gaps?.reported?.length || data.meta?.gaps?.unknown_blocks?.length);
    useEffect(() => { if (hasGaps) setOpen(true); }, [hasGaps]);
    useEffect(() => { setPrepared(''); setCopy(''); setError(''); }, [scope, target, preserve, sections, data.request, data.meta, data.prompt, data.decomposition, data.blockTree, data.figmaUrl, data.imageReference, data.imageNotice, data.visionVerified, data.figmaMeta, data.pageUrl, data.mode, data.selectedPatterns, data.captureIssue, postId, postType, data.title]);
    const available = Boolean(data.request || data.prompt || data.figmaUrl || data.imageReference || data.decomposition);
    const plan = data.planSource || data.decomposition || data.request?.plan || null;
    const outline = summarizePlan(plan).sections;
    const descriptionChanged = Boolean(data.request) && !sameDescription(data.prompt, data.request.original_description);
    const editorSelection = () => {
        const be = window.wp?.data?.select?.('core/block-editor');
        const ids = be?.getSelectedBlockClientIds?.() || [];
        return { blocks: ids.slice(0, 20).map((clientId) => { const block = be.getBlock(clientId);
            return { clientId, name: block?.name || '', path: [...(be.getBlockParents(clientId) || []), clientId].map((id) => ({ name: be.getBlockName(id), index: be.getBlockIndex(id) })), hash: locatorHash(JSON.stringify({ n: block?.name, a: block?.attributes, c: (block?.innerBlocks || []).length })) }; }) };
    };
    const prepare = async () => {
        try {
            const settings = window.taipbSettings || {};
            if (data.request?.source?.post_id && data.request.source.post_id !== postId) throw Error('The previous attempt belongs to another page. Start a new design request for this page first.');
            const base = data.request ? { ...data.request, ...(data.blockTree ? { proposed_block_tree: data.blockTree, proposal_verification: 'not-verified' } : {}), ...(descriptionChanged ? { updated_description: data.prompt, description_changed_since_attempt: true } : {}) } : captureHandoffRequest({ ...data, imageFidelity: { notice: data.imageNotice, vision_verified: data.visionVerified }, postId, postType,
                siteUrl: settings.siteUrl, siteName: settings.siteName, blogId: settings.blogId,
                parentTheme: settings.parentTheme, childTheme: settings.childTheme });
            const result = await prepareHandoff({ request: base, planSource: plan, scope, target, preserve, sectionIndexes: sections, selection: editorSelection(), postId, postType,
                meta: { ...data.meta, handoff_capture_issue: data.captureIssue }, fetchAnalysis: fetchHandoffAnalysis });
            setPrepared(result.prompt); setNotes(result.structured.omissions); setError(''); setCopy(''); setWorkflow(result.analysis?.workflow || null); setWorkflowNote('');
        } catch (e) { setError(e.message); setPrepared(''); }
    };
    // The server decides whether a developer result is required (its pending record); these controls only supply evidence or abandon explicitly.
    const useResult = () => {
        try {
            const parsed = JSON.parse(resultText);
            if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) throw Error('The developer result must be a JSON object.');
            setDeveloperResult(parsed); setWorkflowNote('Developer result kept. It is sent with the next assembly and checked by the server against the exact content; nothing is applied yet.');
        } catch (e) { setWorkflowNote('That is not a valid developer result: ' + e.message); }
    };
    const cancelRequest = async () => {
        try {
            await cancelHandoff({ postId, nonce: workflow?.cancel_nonce, reason: 'Cancelled in the editor.' });
            setWorkflow(null); setDeveloperResult(null); setWorkflowNote('The development request was cancelled and recorded. Your page was not changed.');
        } catch (e) { setWorkflowNote('Cancel failed: ' + (e?.message || 'unknown error')); }
    };
    const copyPrompt = async () => {
        try { await navigator.clipboard.writeText(prepared); setCopy('Copied. You can paste this into a message or a Claude Code/Codex session.'); }
        catch { const field = preview.current?.querySelector('textarea'); field?.focus(); field?.select(); setCopy('Copy is unavailable in this browser. The request is selected; copy it manually, or use Download request.'); }
    };
    const download = () => {
        const url = URL.createObjectURL(new Blob([prepared], { type: 'text/markdown;charset=utf-8' }));
        const link = document.createElement('a'); link.href = url; link.download = `design-help-request-${postId || 'new'}.md`; link.click(); setTimeout(() => URL.revokeObjectURL(url), 1000);
    };
    return <PanelBody title="Get help completing this design" opened={open} onToggle={() => setOpen(!open)}>
        <p>Prepare a request you can send to a developer or use in Claude Code/Codex later. No agent needs to be running. Preparing it does not change your page or contact an AI service.</p>
        {data.request && <p>This includes the request and design context captured for the most recent generation attempt.</p>}
        {data.captureIssue && <Notice status="warning" isDismissible={false}>{data.captureIssue}</Notice>}
        {descriptionChanged && <Notice status="info" isDismissible={false}>Your description has changed since the last attempt. The request will include both and identify the newer description.</Notice>}
        {!available && <Notice status="info" isDismissible={false}>Describe or import your design above first.</Notice>}
        <SelectControl label="What do you want help changing?" value={scope} onChange={setScope} options={[
            { label: 'Choose an area', value: '' }, { label: 'This page', value: 'page' }, { label: 'A section of this page', value: 'section' },
            { label: 'One component', value: 'component' }, { label: 'A specific existing part', value: 'targeted-edit' }, { label: 'The wider site', value: 'site' },
        ]} />
        <TextControl label="Which part needs work?" help="For example: the mobile header, or the pricing section below the hero." value={target} onChange={setTarget} />
        <TextareaControl label="What should stay the same?" help="Everything outside your selected area is preserved by default." value={preserve} onChange={setPreserve} rows={2} />
        {['section', 'component', 'targeted-edit'].includes(scope) && outline.length > 0 && <fieldset>
            <legend>Which plan sections does this cover? Only these are exported in full.</legend>
            {outline.map((section) => <CheckboxControl key={section.index} label={`${section.index + 1}. ${section.intent || 'Untitled section'}`} checked={sections.includes(section.index)}
                onChange={(on) => setSections(on ? [...sections, section.index] : sections.filter((i) => i !== section.index))} />)}
        </fieldset>}
        <Button variant="secondary" disabled={!available || data.busy} onClick={prepare}>Prepare request for help</Button>
        {error && <Notice status="error" isDismissible={false}>{error}</Notice>}
        {workflow?.pending && <Notice status="warning" isDismissible={false}>
            <p>New development is needed for this page, so generated content for it cannot be applied until a verified developer result for that exact content is accepted. This is decided by the site, not by this form.</p>
            <TextareaControl label="Developer result (JSON)" value={resultText} onChange={setResultText} rows={4} />
            <Button variant="secondary" onClick={useResult} disabled={!resultText.trim()}>Use developer result</Button>{' '}
            <Button variant="tertiary" isDestructive onClick={cancelRequest}>Cancel this development request</Button>
        </Notice>}
        {workflowNote && <p role="status">{workflowNote}</p>}
        {prepared && <>
            <p>Review before sharing: this includes your design details and reported gaps. Attach the original design image if you used one. Download a copy before leaving this page; this is not a submitted development job.</p>
            {notes.length > 0 && <Notice status="warning" isDismissible={false}><ul>{notes.map((n) => <li key={n}>{n}</li>)}</ul></Notice>}
            <div ref={preview}><TextareaControl label="Prepared help request" value={prepared} readOnly rows={10} /></div>
            <Button variant="secondary" onClick={copyPrompt}>Copy request</Button>{' '}
            <Button variant="secondary" onClick={download}>Download request</Button>
            {copy && <p role="status">{copy}</p>}
        </>}
    </PanelBody>;
}
