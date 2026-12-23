import { Button, PanelBody } from '@wordpress/components';
import { useState } from '@wordpress/element';
import PatternLibrary from './PatternLibrary';
import BlockLibrary from './BlockLibrary';

/**
 * The pattern and block libraries inside the editor sidebar. Read only: "Ask about this" puts a sentence in the message box and nothing else;
 * it never inserts a pattern or a block. The libraries load only while the panel is open.
 */
export default function LibraryPanel({ postId, onAsk }) {
    const [tab, setTab] = useState('patterns');
    return (
        <PanelBody title="Library" initialOpen={false}>
            <div className="taipb-tabs" role="group" aria-label="Library">
                <Button variant={tab === 'patterns' ? 'primary' : 'secondary'} aria-pressed={tab === 'patterns'} onClick={() => setTab('patterns')}>Patterns</Button>
                <Button variant={tab === 'blocks' ? 'primary' : 'secondary'} aria-pressed={tab === 'blocks'} onClick={() => setTab('blocks')} style={{ marginLeft: 4 }}>Blocks</Button>
            </div>
            {tab === 'patterns' ? <PatternLibrary compact onAsk={onAsk} /> : <BlockLibrary compact postId={postId || 0} onAsk={onAsk} />}
        </PanelBody>
    );
}
