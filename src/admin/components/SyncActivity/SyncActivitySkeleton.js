import { __ } from '@wordpress/i18n';
import { Card, CardBody } from '@wordpress/components';

import Skeleton from '../components/Skeleton';

// The dashboard's layout with grey placeholders where the API data goes, shown while it loads.
const SyncActivitySkeleton = () => (
    <div className="atria-connector-sync is-loading" aria-busy="true">
        {/* Billing period and plan */}
        <section className="atria-connector-billing">
            <Card className="atria-connector-card atria-connector-usage">
                <CardBody>
                    <p className="atria-connector-eyebrow">{__('Billable events this billing period', 'atria-connector')}</p>
                    <Skeleton className="atria-connector-skeleton-hero" />
                    <Skeleton className="atria-connector-skeleton-line w-1/3" />
                    <div className="atria-connector-meter">
                        {[1, 2, 3, 4].map((tier) => (
                            <div key={tier} className="atria-connector-meter-tier">
                                <div className="atria-connector-meter-track" />
                                <Skeleton className="atria-connector-skeleton-line mt-[10px] w-2/3" />
                            </div>
                        ))}
                    </div>
                    <Skeleton className="atria-connector-skeleton-line mt-6 w-1/2" />
                </CardBody>
            </Card>

            <Card className="atria-connector-card atria-connector-plan">
                <CardBody>
                    <p className="atria-connector-eyebrow">{__('This period so far', 'atria-connector')}</p>
                    <Skeleton className="atria-connector-skeleton-title mt-2 w-1/2" />
                    <Skeleton className="atria-connector-skeleton-line mt-6 w-5/6" />
                    <Skeleton className="atria-connector-skeleton-line w-2/3" />
                    <Skeleton className="h-[150px] mt-6 mb-0" />
                </CardBody>
            </Card>
        </section>

        {/* Activity chart */}
        <Card className="atria-connector-card atria-connector-activity">
            <CardBody>
                <h2 className="atria-connector-h2">{__('Activity', 'atria-connector')}</h2>
                <Skeleton className="atria-connector-skeleton-line w-1/4" />
                <Skeleton className="h-[280px] mt-6 mb-0" />
            </CardBody>
        </Card>

        {/* Stat strip */}
        <Card className="atria-connector-card atria-connector-tiles">
            {[
                __('Successful', 'atria-connector'),
                __('Failed', 'atria-connector'),
                __('Daily average', 'atria-connector'),
                __('Forecast for the period', 'atria-connector'),
            ].map((label) => (
                <div key={label} className="atria-connector-tile">
                    <p className="atria-connector-eyebrow">{label}</p>
                    <Skeleton className="atria-connector-skeleton-title mt-2 w-1/2" />
                    <Skeleton className="atria-connector-skeleton-line mb-0 w-3/4" />
                </div>
            ))}
        </Card>

        {/* Collapsed sections */}
        {[
            __('Event types', 'atria-connector'),
            __('Daily breakdown', 'atria-connector'),
            __('Sync queue', 'atria-connector'),
            __('Event log', 'atria-connector'),
            __('Billing history', 'atria-connector'),
        ].map((title) => (
            <Card key={title} className="atria-connector-card atria-connector-acc">
                <div className="atria-connector-acc-head">
                    <span className="atria-connector-acc-title">{title}</span>
                    <span className="atria-connector-acc-summary">
                        <Skeleton className="atria-connector-skeleton-line mb-0 w-[140px]" />
                    </span>
                </div>
            </Card>
        ))}
    </div>
);

export default SyncActivitySkeleton;
