import { Notice } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { STORE_NAME } from '../store';

export default function GenerationStatePanel() {
    const meta = useSelect((select) => select(STORE_NAME).getGenerationMeta(), []);
    if (!meta) return null;
    const gaps = meta.gaps?.reported || [];
    const unknown = meta.gaps?.unknown_blocks || [];
    const withheld = meta.context?.withheld || [];
    return <>
        {gaps.map((gap, i) => <Notice key={i} status="warning" isDismissible={false}>{gap.need}: {gap.why}</Notice>)}
        {unknown.length > 0 && <Notice status="warning" isDismissible={false}>Unknown blocks: {unknown.join(', ')}</Notice>}
        {withheld.length > 0 && <Notice status="warning" isDismissible={false}>Context withheld by budget (not missing components): {withheld.join(', ')}</Notice>}
        {meta.generation && <Notice status="info" isDismissible={false}>Save the inserted content to enroll it for verification. Generation alone does not verify the page.</Notice>}
    </>;
}
