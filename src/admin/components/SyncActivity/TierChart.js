import { __, sprintf } from '@wordpress/i18n';
import { useState, useEffect, useLayoutEffect, useRef } from '@wordpress/element';

import { formatNumber, niceMax, planIndexFor } from './utils';

/**
 * "Against tiers": billable events added up through the billing period, with a line at each plan's limit,
 * so it shows which day the period moved into the next plan. A dashed line runs from today to the forecast.
 *
 * @param {Object}      props
 * @param {Object}      props.series      From tierSeries(): { days, limits }.
 * @param {Array}       props.plans       Plans, for the plan at each point.
 * @param {number|null} props.projected   The period's forecast, or null before there's enough activity.
 * @param {string}      props.selectedKey The day selected (listed in the daily breakdown).
 * @param {Function}    props.onSelect    Called with a day when clicked.
 * @param {string}      props.drawKey     Changes to draw the line again.
 */
const TierChart = ({ series, plans, projected, selectedKey, onSelect, drawKey }) => {
    const wrapRef = useRef(null);
    const tooltipRef = useRef(null);
    const [width, setWidth] = useState(0);
    const [hover, setHover] = useState(null);

    // Follow the container width.
    useEffect(() => {
        const node = wrapRef.current;
        if (!node) {
            return undefined;
        }
        const update = () => setWidth(node.clientWidth);
        update();

        if (window.ResizeObserver) {
            const observer = new window.ResizeObserver(update);
            observer.observe(node);
            return () => observer.disconnect();
        }
        window.addEventListener('resize', update);
        return () => window.removeEventListener('resize', update);
    }, []);

    const { days, limits } = series;
    const narrow = width < 520;
    const height = narrow ? 220 : 280;
    const pad = { left: narrow ? 38 : 46, right: narrow ? 8 : 16, top: 16, bottom: 30 };
    const plotW = Math.max(1, width - pad.left - pad.right);
    const plotH = height - pad.top - pad.bottom;
    const step = plotW / Math.max(1, days.length);

    const past = days.filter((day) => null !== day.total);
    const todayIndex = past.length - 1;
    const total = todayIndex >= 0 ? past[todayIndex].total : 0;

    // Tall enough for the total, the forecast and the next plan limit above them.
    const highest = Math.max(total, projected || 0);
    const nextLimit = limits.find(({ limit }) => limit > highest);
    const yMax = niceMax(Math.max(1, highest, nextLimit ? nextLimit.limit : 0) * 1.08);
    const shownLimits = limits.filter(({ limit }) => limit <= yMax);

    const x = (index) => pad.left + (index + 0.5) * step;
    const y = (value) => pad.top + plotH - Math.min(1, value / yMax) * plotH;

    // A running total only goes up, so straight steps between days read more truly than a curve.
    const line = past.map((day, index) => `${0 === index ? 'M' : 'L'}${x(index).toFixed(1)} ${y(day.total).toFixed(1)}`).join(' ');
    const area = past.length
        ? `${line} L${x(todayIndex).toFixed(1)} ${y(0)} L${x(0).toFixed(1)} ${y(0)} Z`
        : '';
    const showForecast = null !== projected && todayIndex >= 0 && todayIndex < days.length - 1;

    // As many axis labels as fit without touching.
    const labelStep = Math.max(1, Math.ceil(days.length / Math.max(2, Math.floor(plotW / 64))));

    const hovered = null !== hover && hover <= todayIndex ? days[hover] : null;
    const selectedIndex = days.findIndex((day) => day.key === selectedKey && null !== day.total);

    // Keep the tooltip inside the chart.
    useLayoutEffect(() => {
        const tooltip = tooltipRef.current;
        if (!tooltip || !hovered) {
            return;
        }
        const left = x(hover) - tooltip.offsetWidth / 2;
        const clamped = Math.max(0, Math.min(left, width - tooltip.offsetWidth));
        tooltip.style.transform = `translateX(${Math.round(clamped)}px)`;
    });

    return (
        <div className="atria-connector-chart" ref={wrapRef}>
            {width > 0 && (
                <svg
                    className="atria-connector-svg"
                    viewBox={`0 0 ${width} ${height}`}
                    width={width}
                    height={height}
                    role="img"
                    aria-label={__('Billable events this billing period, added up day by day, against the plan limits', 'atria-connector')}
                    onMouseLeave={() => setHover(null)}
                >
                    <defs>
                        <linearGradient id="atria-connector-tier-area" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stopColor="#7038e2" stopOpacity="0.2" />
                            <stop offset="100%" stopColor="#7038e2" stopOpacity="0" />
                        </linearGradient>
                    </defs>

                    {[0, yMax / 2, yMax].map((value) => (
                        <g key={value}>
                            <line
                                x1={pad.left}
                                x2={width - pad.right}
                                y1={y(value)}
                                y2={y(value)}
                                className={0 === value ? 'atria-connector-svg-base' : 'atria-connector-svg-grid'}
                            />
                            <text x={pad.left - 10} y={y(value) + 4} textAnchor="end" className="atria-connector-svg-tick">
                                {formatNumber(value)}
                            </text>
                        </g>
                    ))}

                    {/* A line at each plan's limit: above it, the period moves to the next plan. */}
                    {shownLimits.map(({ key, name, limit }) => (
                        <g key={key}>
                            <line
                                x1={pad.left}
                                x2={width - pad.right}
                                y1={y(limit)}
                                y2={y(limit)}
                                className={`atria-connector-svg-tier${total > limit ? ' is-passed' : ''}`}
                            />
                            <text x={width - pad.right} y={y(limit) - 6} textAnchor="end" className="atria-connector-svg-tier-label">
                                {sprintf(
                                    /* translators: 1: plan name, 2: its event limit. */
                                    __('%1$s · %2$s', 'atria-connector'),
                                    name,
                                    formatNumber(limit)
                                )}
                            </text>
                        </g>
                    ))}

                    {days.map((day, index) =>
                        0 === index % labelStep ? (
                            <text key={day.key} x={x(index)} y={height - 8} textAnchor="middle" className="atria-connector-svg-tick">
                                {day.label}
                            </text>
                        ) : null
                    )}

                    {hovered && (
                        <line x1={x(hover)} x2={x(hover)} y1={pad.top} y2={pad.top + plotH} className="atria-connector-svg-guide" />
                    )}

                    {showForecast && (
                        <line
                            x1={x(todayIndex)}
                            y1={y(total)}
                            x2={x(days.length - 1)}
                            y2={y(projected)}
                            className="atria-connector-svg-forecast"
                        />
                    )}

                    {line && (
                        <g key={drawKey}>
                            <path d={area} className="atria-connector-svg-area" fill="url(#atria-connector-tier-area)" />
                            <path d={line} pathLength="1" className="atria-connector-svg-line" />
                            <circle cx={x(todayIndex)} cy={y(total)} r="4.5" className="atria-connector-svg-dot" />
                        </g>
                    )}

                    {selectedIndex >= 0 && (
                        <>
                            <line
                                x1={x(selectedIndex)}
                                x2={x(selectedIndex)}
                                y1={pad.top}
                                y2={pad.top + plotH}
                                className="atria-connector-svg-pin"
                            />
                            <circle
                                cx={x(selectedIndex)}
                                cy={y(days[selectedIndex].total)}
                                r="5.5"
                                className="atria-connector-svg-dot atria-connector-svg-dot-pin"
                            />
                        </>
                    )}

                    {hovered && (
                        <circle cx={x(hover)} cy={y(hovered.total)} r="5" className="atria-connector-svg-dot atria-connector-svg-focus" />
                    )}

                    {/* Days up to today can be hovered and clicked. */}
                    {past.map((day, index) => (
                        <rect
                            key={day.key}
                            x={pad.left + index * step}
                            y={pad.top}
                            width={step}
                            height={plotH + pad.bottom}
                            className="atria-connector-svg-hit"
                            onMouseEnter={() => setHover(index)}
                            onClick={() => onSelect(day)}
                        />
                    ))}
                </svg>
            )}

            {hovered && (
                <div className="atria-connector-tooltip" ref={tooltipRef}>
                    <p className="atria-connector-tooltip-title">{hovered.long}</p>
                    <p className="atria-connector-tooltip-row">
                        <span>{__('Billable that day', 'atria-connector')}</span>
                        <b>{formatNumber(hovered.billable)}</b>
                    </p>
                    <p className="atria-connector-tooltip-row">
                        <span>{__('Plan so far', 'atria-connector')}</span>
                        <b>{plans[planIndexFor(hovered.total, plans)].name}</b>
                    </p>
                    <p className="atria-connector-tooltip-row atria-connector-tooltip-total">
                        <span>{__('Period so far', 'atria-connector')}</span>
                        <b>{formatNumber(hovered.total)}</b>
                    </p>
                </div>
            )}
        </div>
    );
};

export default TierChart;
