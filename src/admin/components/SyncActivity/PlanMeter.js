import { __, sprintf } from '@wordpress/i18n';
import { useState, useEffect } from '@wordpress/element';

import { SYNC_PLANS } from '../Constants';
import { formatNumber, formatMoney, prefersReducedMotion } from './utils';

const PlanMeter = ({ billable, planIndex, plans = SYNC_PLANS }) => {
    const [grown, setGrown] = useState(prefersReducedMotion);

    // Start empty, then let the fills grow in.
    useEffect(() => {
        if (grown) {
            return undefined;
        }
        let frame = window.requestAnimationFrame(() => {
            frame = window.requestAnimationFrame(() => setGrown(true));
        });
        return () => window.cancelAnimationFrame(frame);
    }, []);

    const last = plans.length - 1;

    return (
        <div className="atria-connector-meter">
            {plans.map((plan, index) => {
                const lower = index > 0 ? plans[index - 1].limit : 0;
                // The last plan has no limit: its bar fills over the same number of events as the one below it.
                const upper = index === last ? lower + Math.max(1, lower - (index > 1 ? plans[index - 2].limit : 0)) : plan.limit;
                const width = Math.max(0, Math.min(1, (billable - lower) / Math.max(1, upper - lower))) * 100;
                const range = index === last
                    ? sprintf(
                        /* translators: %s: lowest number of events in the top tier. */
                        __('%s+', 'atria-connector'),
                        formatNumber(lower + 1)
                    )
                    : sprintf(
                        /* translators: 1: lowest number of events in the tier, 2: highest. */
                        __('%1$s to %2$s', 'atria-connector'),
                        formatNumber(lower > 0 ? lower + 1 : 0),
                        formatNumber(plan.limit)
                    );

                return (
                    <div
                        key={plan.key}
                        className={`atria-connector-meter-tier${index === planIndex ? ' is-current' : ''}`}
                        title={sprintf(
                            /* translators: 1: plan name, 2: event range, 3: monthly price. */
                            __('%1$s: %2$s events, %3$s a month', 'atria-connector'),
                            plan.name,
                            range,
                            formatMoney(plan.price)
                        )}
                    >
                        <div className="atria-connector-meter-track">
                            <div
                                className="atria-connector-meter-fill"
                                style={{ width: `${grown ? width : 0}%`, transitionDelay: `${index * 0.18}s` }}
                            />
                        </div>
                        <div className="atria-connector-meter-legend">
                            <span className="atria-connector-meter-name">{plan.name}</span>
                            <span className="atria-connector-meter-limit">{range}</span>
                        </div>
                    </div>
                );
            })}
        </div>
    );
};

export default PlanMeter;
