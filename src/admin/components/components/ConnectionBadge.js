import { __, sprintf } from '@wordpress/i18n';

import { ATRIA_ENVIRONMENTS } from '../Constants';

// Connection pill. When connected, it names the Atria environment from the store settings, e.g. "Connected to Atria · Sandbox".
const ConnectionBadge = ({ connected, environment = '' }) => {
    const env = ATRIA_ENVIRONMENTS.find(({ value }) => value === environment);

    let label = __('Not connected', 'atria-connector');
    if (connected) {
        label = env
            ? sprintf(
                /* translators: %s: Atria environment, e.g. Sandbox or Production. */
                __('Connected to Atria · %s', 'atria-connector'),
                env.label
            )
            : __('Connected to Atria', 'atria-connector');
    }

    return (
        <span className={`atria-connector-pill atria-connector-pill-${connected ? 'ok' : 'off'}`}>
            <span className="atria-connector-dot" />
            {label}
        </span>
    );
};

export default ConnectionBadge;
