import { createReduxStore, register, select as selectData } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import { captureCompactHandoffRequest, captureHandoffRequest, generationFailureMeta } from '../utils/developmentHandoff.mjs';

const STORE_NAME = 'timberland-ai-page-builder';

const DEFAULT_STATE = {
    prompt: '',
    selectedModel: window.taipbSettings?.defaultModel || '',
    generationMode: 'multi-step', // 'multi-step' or 'direct'
    isGenerating: false,
    isMatching: false,
    isAnalyzing: false,
    isStructuring: false,
    isAssembling: false,
    patternMatches: [],
    selectedPatterns: [],
    clarificationQuestions: [],
    clarificationAnswers: {},
    decomposition: null,
    blockTree: null,
    structureApiResponse: null,
    generatedMarkup: '',
    validationResult: null,
    fidelityReport: null,
    generationMeta: null,
    handoffRequest: null,
    handoffPlanSource: null,
    handoffImage: null,
    handoffCaptureIssue: '',
    developerResult: null,
    apiResponse: null,
    error: null,
    history: [],
    isLoadingHistory: false,
    figmaUrl: '',
    figmaCandidates: null,
    figmaMeta: null,
    isInspectingFigma: false,

    // FG1: set when a plan came from pixels rather than a Figma file, so the review panel can
    // keep saying so after the panel that produced it is gone.
    imageFidelityNotice: '',
    imageVisionVerified: true,
    figmaError: null,
};

function handoffInput(store, postType, postId, prompt, details = {}) {
    const editor = selectData('core/editor'), settings = window.taipbSettings || {};
    return ({ userPrompt: store.getPrompt(), prompt: prompt ?? store.getPrompt(), decomposition: store.getDecomposition(), blockTree: store.getBlockTree(),
        selectedPatterns: details.patterns ?? store.getSelectedPatterns(), generationPath: details.path, clarifications: details.answers || null, figmaUrl: store.getFigmaUrl(), figmaMeta: store.getFigmaMeta(), imageReference: store.getHandoffImage(), imageFidelity: { notice: store.getImageFidelityNotice(), vision_verified: store.isImageVisionVerified() }, mode: store.getGenerationMode(),
        postId, postType, title: editor?.getEditedPostAttribute?.('title') || '', pageUrl: editor?.getCurrentPostLink?.() || '',
        siteUrl: settings.siteUrl, siteName: settings.siteName, blogId: settings.blogId, parentTheme: settings.parentTheme, childTheme: settings.childTheme });
}

function recordHandoff(dispatch, store, postType, postId, prompt, details = {}) {
    const input = handoffInput(store, postType, postId, prompt, details);
    // The plan stays reachable BY REFERENCE (never copied or re-serialized) so a scoped export can narrow it later.
    dispatch.setHandoffPlanSource(input.decomposition || null);
    try { dispatch.setHandoffRequest(captureHandoffRequest(input)); dispatch.setHandoffCaptureIssue(''); }
    catch {
        // Oversize is not a dead end: keep a compact request (plan omitted explicitly) and the plan reference for scoped export.
        try {
            dispatch.setHandoffRequest(captureCompactHandoffRequest(input));
            dispatch.setHandoffCaptureIssue('The full plan could not be included in this request because it is too large. A compact request is available, or choose one section or component to export that part in full detail.');
        } catch {
            dispatch.setHandoffPlanSource(null); dispatch.setHandoffRequest(null);
            dispatch.setHandoffCaptureIssue('The full plan could not be included in this request. Supply the original design and describe the selected area; no shortened plan is being presented as complete.');
        }
    }
}

const actions = {
    setHandoffPlanSource(plan) { return { type: 'SET_HANDOFF_PLAN_SOURCE', plan }; },
    /** Read-only server matching for the export. Sends only the already-narrowed sections; never saves or calls a model. */
    fetchHandoffAnalysis(payload) {
        return async () => apiFetch({ path: '/taipb/v1/handoff/prepare', method: 'POST', data: payload });
    },
    /** Explicit, nonce-protected abandonment of the server's pending development handoff. Never implied by omitting a result. */
    cancelHandoff({ postId, nonce, reason = '' }) {
        return async () => apiFetch({ path: '/taipb/v1/handoff/cancel', method: 'POST', data: { post_id: postId, nonce, reason } });
    },
    /** The developer's returned manifest (bounded data, no code). Sent with /assemble as evidence; the server's pending record is the authority. */
    setDeveloperResult(result) { return { type: 'SET_DEVELOPER_RESULT', result }; },
    setHandoffCaptureIssue(issue) { return { type: 'SET_HANDOFF_CAPTURE_ISSUE', issue }; },
    setHandoffRequest(request) { return { type: 'SET_HANDOFF_REQUEST', request }; },
    setHandoffImage(image) { return { type: 'SET_HANDOFF_IMAGE', image }; },
    setGenerationMeta(meta) { return { type: 'SET_GENERATION_META', meta }; },
    setPrompt(prompt) {
        return { type: 'SET_PROMPT', prompt };
    },

    setModel(model) {
        return { type: 'SET_MODEL', model };
    },

    setGenerating(isGenerating) {
        return { type: 'SET_GENERATING', isGenerating };
    },

    setMatching(isMatching) {
        return { type: 'SET_MATCHING', isMatching };
    },

    setAnalyzing(isAnalyzing) {
        return { type: 'SET_ANALYZING', isAnalyzing };
    },

    setPatternMatches(matches) {
        return { type: 'SET_PATTERN_MATCHES', matches };
    },

    selectPatterns(patternIds) {
        return { type: 'SELECT_PATTERNS', patternIds };
    },

    togglePattern(patternId) {
        return { type: 'TOGGLE_PATTERN', patternId };
    },

    clearMatches() {
        return { type: 'CLEAR_MATCHES' };
    },

    setClarificationQuestions(questions) {
        return { type: 'SET_CLARIFICATION_QUESTIONS', questions };
    },

    setClarificationAnswer(questionId, value) {
        return { type: 'SET_CLARIFICATION_ANSWER', questionId, value };
    },

    clearClarification() {
        return { type: 'CLEAR_CLARIFICATION' };
    },

    setDecomposition(decomposition) {
        return { type: 'SET_DECOMPOSITION', decomposition };
    },

    clearDecomposition() {
        return { type: 'CLEAR_DECOMPOSITION' };
    },

    setGenerationMode(mode) {
        return { type: 'SET_GENERATION_MODE', mode };
    },

    setBlockTree(blockTree) {
        return { type: 'SET_BLOCK_TREE', blockTree };
    },

    clearBlockTree() {
        return { type: 'CLEAR_BLOCK_TREE' };
    },

    setStructuring(isStructuring) {
        return { type: 'SET_STRUCTURING', isStructuring };
    },

    setAssembling(isAssembling) {
        return { type: 'SET_ASSEMBLING', isAssembling };
    },

    setStructureApiResponse(apiResponse) {
        return { type: 'SET_STRUCTURE_API_RESPONSE', apiResponse };
    },

    setResult(markup, validation, apiResponse, fidelity = null) {
        return {
            type: 'SET_RESULT',
            markup,
            validation,
            apiResponse,
            fidelity,
        };
    },

    setFigmaUrl(figmaUrl) {
        return { type: 'SET_FIGMA_URL', figmaUrl };
    },

    /**
     * Read a Figma link and offer its candidate pages for review.
     *
     * Deliberately stops at "here are the candidates". Picking one is the operator's, and the
     * plan they pick then goes through the SAME confirmation panel a typed prompt produces --
     * there is no Figma-specific review path, because a second path is a path where nobody looks.
     */
    inspectFigma(url, depth, refresh = false) {
        return async ({ dispatch }) => {
            dispatch.setHandoffImage(null); dispatch.setHandoffRequest(null); dispatch.setGenerationMeta(null); dispatch.setHandoffCaptureIssue('');
            dispatch({ type: 'SET_INSPECTING_FIGMA', isInspectingFigma: true });
            dispatch({ type: 'SET_FIGMA_ERROR', figmaError: null });
            dispatch.clearDecomposition();
            dispatch.clearBlockTree();

            try {
                const result = await apiFetch({
                    path: '/taipb/v1/figma/inspect',
                    method: 'POST',
                    data: { url, depth, refresh },
                });

                dispatch({
                    type: 'SET_FIGMA_CANDIDATES',
                    candidates: result.candidates || [],
                    meta: {
                        file: result.file,
                        node: result.node,
                        depth: result.depth,
                        skipped: result.skipped,
                        truncated: result.truncated,
                        source: result.source,
                        cached: result.cached,
                    },
                });
            } catch (e) {
                // The code matters more than the message: a 429 is retried unchanged, a bad host
                // is the operator's link to fix, and a missing token is a settings trip. Collapsing
                // them into one "something went wrong" is what sends people to rotate a working
                // token.
                dispatch({
                    type: 'SET_FIGMA_ERROR',
                    figmaError: {
                        code: e?.code || 'unknown',
                        message: e?.message || 'Could not read that Figma file.',
                    },
                });
            } finally {
                dispatch({ type: 'SET_INSPECTING_FIGMA', isInspectingFigma: false });
            }
        };
    },

    /**
     * Hand one candidate's plan to the normal review flow.
     *
     * The prompt is seeded, not replaced silently: `/structure` rejects an empty prompt, and a
     * design cannot state what the page is FOR, which content is real and which is placeholder, or
     * what tone to keep. The seed names the frame so the operator can see what it refers to, and
     * the existing prompt box stays editable so they can say the part the design cannot.
     */
    /**
     * Bring a chosen page's own images into the media library, and put their attachment IDs into
     * the plan.
     *
     * Separate from choosing the page, and explicit, because this writes files to the site.
     * `/figma/inspect` lists 17 candidates for one file; importing on inspection would drop a whole
     * file's imagery into the library before anyone had picked anything.
     *
     * Failure is NOT fatal to the plan. A page built with the right blocks and no pictures is worth
     * more than no page, and the fidelity report will say the images are missing -- which is
     * exactly the signal it exists to give.
     */
    importFigmaAssets(url, decomposition) {
        return async ({ dispatch }) => {
            const refs = [];

            (decomposition?.sections || []).forEach((section) => {
                (section.structure || []).forEach((group) => {
                    (group.image_refs || []).forEach((ref) => {
                        if (!refs.includes(ref)) {
                            refs.push(ref);
                        }
                    });
                });
            });

            if (refs.length === 0) {
                return decomposition;
            }

            let attachments = {};

            try {
                const res = await apiFetch({
                    path: '/taipb/v1/figma/import-assets',
                    method: 'POST',
                    data: { url, refs },
                });
                attachments = res.attachments || {};
            } catch (e) {
                dispatch({
                    type: 'SET_FIGMA_ERROR',
                    figmaError: {
                        code: e?.code || 'unknown',
                        message: `${e?.message || 'Could not import the design\'s images.'} The page can still be built without them.`,
                    },
                });

                return decomposition;
            }

            // Rewrite the plan so each group carries the IDs for its own images, which is what the
            // prompt's `[IMAGE_FILE]` rule needs. Done here rather than server-side so the operator
            // reviews the plan they will actually generate from.
            const next = JSON.parse(JSON.stringify(decomposition));

            (next.sections || []).forEach((section) => {
                (section.structure || []).forEach((group) => {
                    const ids = (group.image_refs || [])
                        .map((ref) => attachments[ref])
                        .filter((id) => typeof id === 'number');

                    if (ids.length > 0) {
                        group.image_ids = ids;
                    }
                });
            });

            return next;
        };
    },

    applyFigmaCandidate(candidate) {
        return async ({ dispatch, select: storeSelect }) => {
            const existing = (storeSelect.getPrompt() || '').trim();
            const name = candidate?.name || 'this frame';

            if (existing === '') {
                dispatch.setPrompt(
                    `Build the "${name}" page from the linked Figma frame. ` +
                        'Treat the text in the plan as the real copy unless it reads as placeholder.'
                );
            }

            // Import this page's images BEFORE the plan goes to review, so the operator confirms
            // the plan that will actually be generated from -- attachment IDs included. Doing it
            // after would mean reviewing one plan and generating from another.
            dispatch({ type: 'SET_INSPECTING_FIGMA', isInspectingFigma: true });

            let plan = candidate.decomposition;

            try {
                plan = await dispatch.importFigmaAssets(
                    storeSelect.getFigmaUrl(),
                    candidate.decomposition
                );
            } finally {
                dispatch({ type: 'SET_INSPECTING_FIGMA', isInspectingFigma: false });
            }

            dispatch.setDecomposition(plan);
        };
    },

    /**
     * FG1's reduced-fidelity input: derive a plan from an uploaded image.
     *
     * Dispatches `setDecomposition` exactly as the Figma path and a typed prompt do, so the same
     * review panel takes over and there is no second confirm step to keep correct. The whole point
     * is that a screenshot is a WORSE INPUT to the same pipeline, not a different pipeline.
     */
    decomposeImage(attachmentId, attachmentName) {
        return async ({ dispatch, select: storeSelect }) => {
            dispatch.clearDecomposition(); dispatch.clearBlockTree();
            dispatch.setHandoffImage({ attachment_id: attachmentId, name: attachmentName || '' });
            dispatch({ type: 'SET_IMAGE_FIDELITY', notice: 'Image reading has not completed for this reference.', visionVerified: false });
            dispatch.setFigmaUrl(''); dispatch.setGenerationMeta(null); dispatch.setHandoffCaptureIssue('');
            dispatch.setHandoffRequest(null);
            dispatch({ type: 'SET_INSPECTING_FIGMA', isInspectingFigma: true });
            dispatch.setError(null);

            try {
                const res = await apiFetch({
                    path: '/taipb/v1/decompose-image',
                    method: 'POST',
                    data: { attachment_id: attachmentId },
                });

                const existing = (storeSelect.getPrompt() || '').trim();

                if (existing === '') {
                    dispatch.setPrompt(
                        `Build this page from the uploaded design "${attachmentName || 'image'}". ` +
                            'Treat the text in the plan as the real copy unless it reads as placeholder.'
                    );
                }

                // Carried into the store so the review panel can keep saying "reduced" -- the
                // notice is on the payload, not only on the screen that produced it.
                dispatch({
                    type: 'SET_IMAGE_FIDELITY',
                    notice: res.notice || '',
                    visionVerified: res.vision_verified !== false,
                });

                dispatch.setDecomposition(res.decomposition);
            } catch (err) {
                // The server's message. A local error map in a panel has already hidden one real
                // failure in this plugin, and this route's failures are genuinely different from
                // each other -- an unsupported type, an oversized image, an unverified provider.
                dispatch.setError(err?.message || 'Could not read that image as a design.');
            } finally {
                dispatch({ type: 'SET_INSPECTING_FIGMA', isInspectingFigma: false });
            }
        };
    },

    setError(error) {
        return { type: 'SET_ERROR', error };
    },

    clearResult() {
        return { type: 'CLEAR_RESULT' };
    },

    setHistory(history) {
        return { type: 'SET_HISTORY', history };
    },

    setLoadingHistory(isLoading) {
        return { type: 'SET_LOADING_HISTORY', isLoading };
    },

    /**
     * Step 1: Route based on generation mode.
     * Multi-step: decompose → layout plan → structure → assemble → preview
     * Direct: keyword match → clarify → generate → preview
     */
    checkMatches(prompt, postType, postId) {
        return async ({ dispatch, select: storeSelect }) => {
            dispatch.setMatching(true);
            dispatch.setError(null);
            dispatch.clearMatches();
            dispatch.clearClarification();
            dispatch.clearResult();
            dispatch.clearDecomposition();
            dispatch.clearBlockTree();

            const mode = storeSelect.getGenerationMode();

            if (mode === 'multi-step') {
                // Multi-step: always start with decomposition
                try {
                    const decomp = await apiFetch({
                        path: '/taipb/v1/decompose',
                        method: 'POST',
                        data: { prompt },
                    });

                    if (
                        decomp.has_sections &&
                        decomp.decomposition?.sections?.length > 0
                    ) {
                        dispatch.setDecomposition(decomp.decomposition);
                        dispatch.setMatching(false);
                        return;
                    }
                } catch {
                    // Decomposition failed — fall through to direct mode
                }
            }

            // Direct mode (or multi-step fallback): keyword matching
            try {
                // Try LLM-based decomposition first even in direct mode
                if (mode === 'direct') {
                    try {
                        const decomp = await apiFetch({
                            path: '/taipb/v1/decompose',
                            method: 'POST',
                            data: { prompt },
                        });

                        if (
                            decomp.has_sections &&
                            decomp.decomposition?.sections?.length > 0
                        ) {
                            dispatch.setDecomposition(decomp.decomposition);
                            dispatch.setMatching(false);
                            return;
                        }
                    } catch {
                        // Decomposition failed — fall through to keyword matching
                    }
                }

                const result = await apiFetch({
                    path: '/taipb/v1/match',
                    method: 'POST',
                    data: { prompt },
                });

                if (result.has_matches && result.matches.length > 0) {
                    const matches = result.matches;

                    const strongMatches = matches.filter(
                        (m) => m.score >= 8
                    );

                    const singleDominant =
                        matches.length === 1 ||
                        (matches[0].score >= 8 &&
                            (matches.length < 2 ||
                                matches[0].score >=
                                    matches[1].score * 1.5));

                    if (singleDominant && strongMatches.length <= 1) {
                        dispatch.setMatching(false);
                        dispatch.analyzePatterns(prompt, postType, postId, [
                            matches[0].id,
                        ]);
                        return;
                    }

                    if (strongMatches.length >= 2) {
                        dispatch.setMatching(false);
                        dispatch.analyzePatterns(
                            prompt,
                            postType,
                            postId,
                            strongMatches.map((m) => m.id)
                        );
                        return;
                    }

                    dispatch.setPatternMatches(matches);
                } else {
                    dispatch.generateWithPatterns(
                        prompt,
                        postType,
                        postId,
                        []
                    );
                }
            } catch {
                dispatch.generateWithPatterns(prompt, postType, postId, []);
            } finally {
                dispatch.setMatching(false);
            }
        };
    },

    /**
     * Step 2: Analyze patterns + prompt for ambiguities.
     * If questions exist, show them. Otherwise, proceed to generation.
     */
    analyzePatterns(prompt, postType, postId, usePatterns) {
        return async ({ dispatch }) => {
            if (!usePatterns || usePatterns.length === 0) {
                dispatch.generateWithPatterns(prompt, postType, postId, []);
                return;
            }

            dispatch.setAnalyzing(true);
            dispatch.setError(null);
            dispatch.selectPatterns(usePatterns);

            try {
                const result = await apiFetch({
                    path: '/taipb/v1/analyze',
                    method: 'POST',
                    data: { prompt, use_patterns: usePatterns },
                });

                if (result.has_questions) {
                    dispatch.setClarificationQuestions(result.questions);
                    // Set defaults
                    for (const q of result.questions) {
                        if (q.default) {
                            dispatch.setClarificationAnswer(q.id, q.default);
                        }
                    }
                } else {
                    dispatch.generateWithPatterns(
                        prompt,
                        postType,
                        postId,
                        usePatterns
                    );
                }
            } catch {
                // Analysis failed — proceed without clarification
                dispatch.generateWithPatterns(
                    prompt,
                    postType,
                    postId,
                    usePatterns
                );
            } finally {
                dispatch.setAnalyzing(false);
            }
        };
    },

    /**
     * Step 3: Generate with optional pattern selections and clarification answers.
     */
    generateWithPatterns(prompt, postType, postId, usePatterns, answers) {
        return async ({ dispatch, select: storeSelect }) => {
            dispatch.setGenerating(true);
            dispatch.setError(null);
            dispatch.clearMatches();

            // Append clarification context to the prompt if answers provided
            let finalPrompt = prompt;
            if (answers && Object.keys(answers).length > 0) {
                const clarifications = [];
                for (const [key, value] of Object.entries(answers)) {
                    // Strip pattern ID prefix if present (e.g., "pattern_123__hero_content_location")
                    const baseKey = key.includes('__')
                        ? key.split('__').pop()
                        : key;

                    if (baseKey === 'hero_content_location') {
                        if (value === 'data_fields') {
                            clarifications.push(
                                'Apply title/text changes to the block data fields (title, subtitle, text), NOT to InnerBlocks.'
                            );
                        } else if (value === 'innerblocks') {
                            clarifications.push(
                                'Apply title/text changes to the InnerBlocks (wp:heading, wp:paragraph), NOT to data fields.'
                            );
                        } else if (value === 'both') {
                            clarifications.push(
                                'Apply title/text changes to BOTH the block data fields AND the InnerBlocks.'
                            );
                        }
                    } else if (baseKey === 'image_handling') {
                        if (value === 'keep') {
                            clarifications.push(
                                'Keep the existing pattern image unchanged.'
                            );
                        } else if (value === 'clear') {
                            clarifications.push(
                                'Remove the image so I can set it manually.'
                            );
                        } else if (value === 'provide_name') {
                            const valueKey = key.includes('__')
                                ? key.replace(
                                      'image_handling',
                                      'image_handling_value'
                                  )
                                : 'image_handling_value';
                            const filename = answers[valueKey] || '';
                            if (filename) {
                                clarifications.push(
                                    `Use the image named "${filename}" from the media library for the image field.`
                                );
                            }
                        } else if (value === 'provide_url') {
                            const valueKey = key.includes('__')
                                ? key.replace(
                                      'image_handling',
                                      'image_handling_value'
                                  )
                                : 'image_handling_value';
                            const url = answers[valueKey] || '';
                            if (url) {
                                clarifications.push(
                                    `Use this image URL for the image field: ${url}`
                                );
                            }
                        }
                    }
                }
                if (clarifications.length > 0) {
                    finalPrompt +=
                        '\n\n[User clarifications: ' +
                        clarifications.join(' ') +
                        ']';
                }
            }

            // Append structured layout plan from decomposition if available
            const decomposition = storeSelect.getDecomposition();
            if (decomposition?.sections?.length > 0) {
                const structuredHint = decomposition.sections
                    .map((s, i) => {
                        let hint = `Section ${i + 1}: ${s.intent}`;
                        if (s.pattern_hint) {
                            hint += ` (use pattern: ${s.pattern_hint})`;
                        }
                        if (s.content) {
                            Object.entries(s.content).forEach(([k, v]) => {
                                if (v) {
                                    hint += `\n  ${k}: ${v}`;
                                }
                            });
                        }
                        return hint;
                    })
                    .join('\n\n');

                finalPrompt +=
                    '\n\n[Structured layout plan:\n' +
                    structuredHint +
                    '\n]';
            }

            // Get selected model
            const model = storeSelect.getModel();

            try {
                recordHandoff(dispatch, storeSelect, postType, postId, finalPrompt, { path: 'direct', patterns: usePatterns || [], answers });
                const data = {
                    prompt: finalPrompt,
                    decomposition: storeSelect.getDecomposition() || {},
                    post_type: postType || 'page',
                    post_id: postId || null,
                };
                if (usePatterns && usePatterns.length > 0) {
                    data.use_patterns = usePatterns;
                }
                if (model) {
                    data.model = model;
                }

                const result = await apiFetch({
                    path: '/taipb/v1/generate',
                    method: 'POST',
                    data,
                });

                if (result.error) {
                    dispatch.setError(result.error);
                } else {
                    dispatch.setGenerationMeta(result);
                    dispatch.setResult(
                        result.markup,
                        result.validation,
                        result.api_response
                    );
                }
            } catch (err) {
                const message =
                    err?.message ||
                    err?.error ||
                    err?.data?.message ||
                    (typeof err === 'string'
                        ? err
                        : 'Generation failed. Please try again.');
                dispatch.setGenerationMeta(generationFailureMeta(err));
                dispatch.setError(message);
            } finally {
                dispatch.setGenerating(false);
                dispatch.clearClarification();
                dispatch.clearDecomposition();
            }
        };
    },

    /**
     * Multi-step Step 2: Generate a JSON block tree from the confirmed layout plan.
     * Calls the /structure endpoint which uses a simplified LLM prompt.
     */
    generateStructure(prompt, postType, postId) {
        return async ({ dispatch, select: storeSelect }) => {
            dispatch.setStructuring(true);
            dispatch.setError(null);

            const decomposition = storeSelect.getDecomposition();
            if (!decomposition?.sections?.length) {
                dispatch.setError(
                    'No layout plan available. Please start over.'
                );
                dispatch.setStructuring(false);
                return;
            }

            recordHandoff(dispatch, storeSelect, postType, postId, prompt, { path: 'structured', patterns: decomposition.suggested_pattern_ids || [] });

            const usePatterns = decomposition.suggested_pattern_ids || [];
            const model = storeSelect.getModel();

            try {
                const data = {
                    prompt,
                    decomposition,
                    use_patterns: usePatterns,
                };
                if (model) {
                    data.model = model;
                }

                const result = await apiFetch({
                    path: '/taipb/v1/structure',
                    method: 'POST',
                    data,
                });

                if (result.block_tree?.blocks?.length > 0) {
                    dispatch.setGenerationMeta(result);
                    dispatch.setBlockTree(result.block_tree);
                    if (result.api_response) {
                        dispatch.setStructureApiResponse(result.api_response);
                    }
                } else {
                    throw new Error('Structure generation returned no blocks. Review the plan or budget before retrying.');
                }
            } catch (err) {
                const message =
                    err?.message ||
                    err?.data?.message ||
                    'Structure generation failed.';

                dispatch.setGenerationMeta(generationFailureMeta(err));
                dispatch.setError(message);
            } finally {
                dispatch.setStructuring(false);
            }
        };
    },

    /**
     * Multi-step Step 3: Assemble a block tree into valid markup.
     * Calls the /assemble endpoint (PHP only, no LLM).
     */
    assembleMarkup(postType, postId) {
        return async ({ dispatch, select: storeSelect }) => {
            dispatch.setAssembling(true);
            dispatch.setError(null);

            const blockTree = storeSelect.getBlockTree();
            const prompt = storeSelect.getPrompt();

            if (!blockTree?.blocks?.length) {
                dispatch.setError('No block tree to assemble.');
                dispatch.setAssembling(false);
                return;
            }

            try {
                const result = await apiFetch({
                    path: '/taipb/v1/assemble',
                    method: 'POST',
                    data: {
                        block_tree: blockTree,
                        gaps: storeSelect.getGenerationMeta()?.gaps?.reported || [],
                        withheld: storeSelect.getGenerationMeta()?.context?.withheld || [],
                        prompt,
                        post_id: postId || null,
                        post_type: postType || 'page',
                        // Sent so /assemble can report how much of the confirmed plan survived.
                        // Validation already says every field NAME is real; this is the separate
                        // question of whether the page resembles what was confirmed, and the two
                        // are shown side by side rather than merged.
                        decomposition: storeSelect.getDecomposition() || null,
                        // Evidence only. Whether a developer result is REQUIRED is decided by the server's pending record, not by sending or omitting this.
                        developer_result: storeSelect.getDeveloperResult() || undefined,
                    },
                });

                // Combine structure + assembly token usage for display
                const structureResponse = storeSelect.getStructureApiResponse();
                const combinedResponse = structureResponse
                    ? {
                          model: structureResponse.model,
                          input_tokens: structureResponse.input_tokens,
                          output_tokens: structureResponse.output_tokens,
                      }
                    : { model: 'assembled', input_tokens: 0, output_tokens: 0 };

                dispatch.setGenerationMeta({ ...storeSelect.getGenerationMeta(), generation: result.generation });
                dispatch.setResult(
                    result.markup,
                    result.validation,
                    combinedResponse,
                    result.fidelity || null
                );
            } catch (err) {
                const message =
                    err?.message ||
                    err?.data?.message ||
                    'Assembly failed. Please try again.';
                dispatch.setError(message);
            } finally {
                dispatch.setAssembling(false);
                dispatch.clearDecomposition();
            }
        };
    },

    fetchHistory(postId) {
        return async ({ dispatch }) => {
            dispatch.setLoadingHistory(true);

            try {
                const params = new URLSearchParams({ per_page: '10' });
                if (postId) {
                    params.set('post_id', postId);
                }

                const result = await apiFetch({
                    path: `/taipb/v1/history?${params.toString()}`,
                });

                dispatch.setHistory(result.items || []);
            } catch {
                // Silently fail for history
            } finally {
                dispatch.setLoadingHistory(false);
            }
        };
    },
};

const reducer = (state = DEFAULT_STATE, action) => {
    switch (action.type) {
        case 'SET_DEVELOPER_RESULT':
            return { ...state, developerResult: action.result };
        case 'SET_HANDOFF_CAPTURE_ISSUE':
            return { ...state, handoffCaptureIssue: action.issue };
        case 'SET_HANDOFF_PLAN_SOURCE':
            return { ...state, handoffPlanSource: action.plan };
        case 'SET_HANDOFF_REQUEST':
            return { ...state, handoffRequest: action.request, ...(action.request ? {} : { handoffPlanSource: null }) };
        case 'SET_HANDOFF_IMAGE':
            return { ...state, handoffImage: action.image };
        case 'SET_PROMPT':
            return { ...state, prompt: action.prompt };

        case 'SET_MODEL':
            return { ...state, selectedModel: action.model };

        case 'SET_GENERATING':
            return { ...state, isGenerating: action.isGenerating, ...(action.isGenerating ? { generationMeta: null, generatedMarkup: '', validationResult: null } : {}) };

        case 'SET_MATCHING':
            return { ...state, isMatching: action.isMatching, ...(action.isMatching ? { generationMeta: null, handoffRequest: null, handoffPlanSource: null, handoffCaptureIssue: '' } : {}) };

        case 'SET_ANALYZING':
            return { ...state, isAnalyzing: action.isAnalyzing };

        case 'SET_PATTERN_MATCHES':
            return { ...state, patternMatches: action.matches };

        case 'SELECT_PATTERNS':
            return { ...state, selectedPatterns: action.patternIds };

        case 'TOGGLE_PATTERN':
            return {
                ...state,
                selectedPatterns: state.selectedPatterns.includes(
                    action.patternId
                )
                    ? state.selectedPatterns.filter(
                          (id) => id !== action.patternId
                      )
                    : [...state.selectedPatterns, action.patternId],
            };

        case 'CLEAR_MATCHES':
            return { ...state, patternMatches: [], selectedPatterns: [] };

        case 'SET_CLARIFICATION_QUESTIONS':
            return { ...state, clarificationQuestions: action.questions };

        case 'SET_CLARIFICATION_ANSWER':
            return {
                ...state,
                clarificationAnswers: {
                    ...state.clarificationAnswers,
                    [action.questionId]: action.value,
                },
            };

        case 'CLEAR_CLARIFICATION':
            return {
                ...state,
                clarificationQuestions: [],
                clarificationAnswers: {},
            };

        case 'SET_FIGMA_URL':
            // Editing the URL drops the previous file's candidates. Keeping them on screen means
            // "Review this page" can import a plan derived from a file the operator has already
            // navigated away from -- and every section of it would carry the OLD file key, so the
            // provenance trail would point at the wrong document while looking perfectly intact.
            return {
                ...state,
                figmaUrl: action.figmaUrl,
                figmaCandidates: null,
                figmaMeta: null,
                figmaError: null,
            };

        case 'SET_INSPECTING_FIGMA':
            return { ...state, isInspectingFigma: action.isInspectingFigma };

        case 'SET_IMAGE_FIDELITY':
            return {
                ...state,
                imageFidelityNotice: action.notice,
                imageVisionVerified: action.visionVerified,
            };

        case 'SET_FIGMA_ERROR':
            return { ...state, figmaError: action.figmaError };

        case 'SET_FIGMA_CANDIDATES':
            return {
                ...state,
                figmaCandidates: action.candidates,
                figmaMeta: action.meta,
                figmaError: null,
            };

        case 'SET_DECOMPOSITION':
            return { ...state, decomposition: action.decomposition };

        case 'CLEAR_DECOMPOSITION':
            return { ...state, decomposition: null };

        case 'SET_GENERATION_MODE':
            return { ...state, generationMode: action.mode };

        case 'SET_BLOCK_TREE':
            return { ...state, blockTree: action.blockTree };

        case 'CLEAR_BLOCK_TREE':
            return { ...state, blockTree: null, structureApiResponse: null };

        case 'SET_STRUCTURING':
            return { ...state, isStructuring: action.isStructuring, ...(action.isStructuring ? { blockTree: null, generationMeta: null, generatedMarkup: '', validationResult: null } : {}) };

        case 'SET_ASSEMBLING':
            return { ...state, isAssembling: action.isAssembling };

        case 'SET_STRUCTURE_API_RESPONSE':
            return { ...state, structureApiResponse: action.apiResponse };

        case 'SET_GENERATION_META':
            return { ...state, generationMeta: action.meta };

        case 'SET_RESULT':
            return {
                ...state,
                generatedMarkup: action.markup,
                validationResult: action.validation,
                apiResponse: action.apiResponse,
                // Null on the direct path, which never had a confirmed plan to compare against.
                fidelityReport: action.fidelity ?? null,
                error: null,
            };

        case 'SET_ERROR':
            return { ...state, error: action.error };

        case 'CLEAR_RESULT':
            return {
                ...state,
                generatedMarkup: '',
                validationResult: null,
                apiResponse: null,
                error: null,
            };

        case 'SET_HISTORY':
            return { ...state, history: action.history };

        case 'SET_LOADING_HISTORY':
            return { ...state, isLoadingHistory: action.isLoading };

        default:
            return state;
    }
};

const selectors = {
    getHandoffCaptureIssue: (state) => state.handoffCaptureIssue,
    getDeveloperResult: (state) => state.developerResult,
    getHandoffRequest: (state) => state.handoffRequest,
    getHandoffPlanSource: (state) => state.handoffPlanSource,
    getHandoffImage: (state) => state.handoffImage,
    getPrompt: (state) => state.prompt,
    getFigmaUrl: (state) => state.figmaUrl,
    getGenerationMeta: (state) => state.generationMeta,
    getFidelityReport: (state) => state.fidelityReport,
    getFigmaCandidates: (state) => state.figmaCandidates,
    getFigmaMeta: (state) => state.figmaMeta,
    isInspectingFigma: (state) => state.isInspectingFigma,
    getImageFidelityNotice: (state) => state.imageFidelityNotice,
    isImageVisionVerified: (state) => state.imageVisionVerified,
    getFigmaError: (state) => state.figmaError,
    getModel: (state) => state.selectedModel,
    getGenerationMode: (state) => state.generationMode,
    isGenerating: (state) => state.isGenerating,
    isMatching: (state) => state.isMatching,
    isAnalyzing: (state) => state.isAnalyzing,
    isStructuring: (state) => state.isStructuring,
    isAssembling: (state) => state.isAssembling,
    getPatternMatches: (state) => state.patternMatches,
    getSelectedPatterns: (state) => state.selectedPatterns,
    getClarificationQuestions: (state) => state.clarificationQuestions,
    getClarificationAnswers: (state) => state.clarificationAnswers,
    getDecomposition: (state) => state.decomposition,
    getBlockTree: (state) => state.blockTree,
    getStructureApiResponse: (state) => state.structureApiResponse,
    getGeneratedMarkup: (state) => state.generatedMarkup,
    getValidationResult: (state) => state.validationResult,
    getApiResponse: (state) => state.apiResponse,
    getError: (state) => state.error,
    getHistory: (state) => state.history,
    isLoadingHistory: (state) => state.isLoadingHistory,
};

const store = createReduxStore(STORE_NAME, {
    reducer,
    actions,
    selectors,
});

register(store);

export default store;
export { STORE_NAME };
