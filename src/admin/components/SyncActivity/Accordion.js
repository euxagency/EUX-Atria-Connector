import { forwardRef } from '@wordpress/element';
import { Card } from '@wordpress/components';

const Accordion = forwardRef(({ title, summary, open, onToggle, children }, ref) => (
    <Card ref={ref} className={`atria-connector-card atria-connector-acc${open ? ' is-open' : ''}`}>
        <button type="button" className="atria-connector-acc-head" aria-expanded={open} onClick={onToggle}>
            <span className="atria-connector-acc-title">{title}</span>
            <span className="atria-connector-acc-summary">{summary}</span>
            <span className="atria-connector-acc-chev" aria-hidden="true" />
        </button>
        <div className="atria-connector-acc-body">
            <div className="atria-connector-acc-inner">
                <div className="atria-connector-acc-pad">{children}</div>
            </div>
        </div>
    </Card>
));

export default Accordion;
