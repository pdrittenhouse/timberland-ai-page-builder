import { PanelBody } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import ModelSelector from './ModelSelector';
import GenerationModeToggle from './GenerationModeToggle';
import PromptInput from './PromptInput';
import FigmaImportPanel from './FigmaImportPanel';
import ImageDecomposePanel from './ImageDecomposePanel';
import LayoutPlanPanel from './LayoutPlanPanel';
import StructureReviewPanel from './StructureReviewPanel';
import PatternMatch from './PatternMatch';
import ClarificationPanel from './ClarificationPanel';
import PreviewPanel from './PreviewPanel';
import FidelityPanel from './FidelityPanel';
import GenerationStatePanel from './GenerationStatePanel';
import DevelopmentHandoffPanel from './DevelopmentHandoffPanel';
import InsertButton from './InsertButton';
import HistoryPanel from './HistoryPanel';
import ConversationPanel from './ConversationPanel';

export default function Sidebar() {
    const postType = useSelect(
        (select) => select('core/editor')?.getCurrentPostType?.() || 'page',
        []
    );

    const postId = useSelect(
        (select) => select('core/editor')?.getCurrentPostId?.() || null,
        []
    );

    const conversations = useSelect(() => !!window.taipbSettings?.conversations, []);

    return (
        <>
            {conversations && <ConversationPanel postId={postId} postType={postType} />}
            <PanelBody title="Generate Layout" initialOpen={true}>
                <ModelSelector />
                <GenerationModeToggle />
                <PromptInput postType={postType} postId={postId} />
                <FigmaImportPanel />
                {/* Below the Figma panel on purpose: a URL is strictly more capable, so the
                    better input is the one you reach first. */}
                <ImageDecomposePanel />
                <LayoutPlanPanel postType={postType} postId={postId} />
                <StructureReviewPanel postType={postType} postId={postId} />
                <PatternMatch postType={postType} postId={postId} />
                <ClarificationPanel postType={postType} postId={postId} />
                <PreviewPanel />
                <FidelityPanel />
                <GenerationStatePanel />
                <DevelopmentHandoffPanel postId={postId} postType={postType} />
                <InsertButton />
            </PanelBody>

            <PanelBody title="History" initialOpen={false}>
                <HistoryPanel postId={postId} />
            </PanelBody>
        </>
    );
}
