import { __, sprintf } from '@wordpress/i18n';
import { useState, useEffect, createInterpolateElement } from '@wordpress/element';
import { Button, Card, CardBody, Spinner, Snackbar } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';

import Layout from './components/Layout';
import ConnectionBadge from './components/ConnectionBadge';
import Skeleton from './components/Skeleton';
import CustomInput from './components/CustomInput';
import BulkSync from './Settings/BulkSync';
import useSnackbar from '../hooks/useSnackbar';
import { CONNECTION_PATH } from './Constants';

const Settings = () => {
    const [connected, setConnected] = useState(false);
    const [connectedEmail, setConnectedEmail] = useState('');
    const [environment, setEnvironment] = useState('');
    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const { snackbar, setSnackbar, showSuccess, showError } = useSnackbar();

    // Fetch the connection status on load.
    useEffect(() => {
        fetchConnection();
    }, []);

    // Fetch the connection status from backend.
    const fetchConnection = async () => {
        try {
            const res = await apiFetch({ path: CONNECTION_PATH });
            if (res.success) {
                setConnected(res.data.connected);
                setConnectedEmail(res.data.email || '');
                setEnvironment(res.data.environment || '');
                setEmail(res.data.email || '');
            }
        } catch (err) {
            console.error('Error fetching connection:', err);
        } finally {
            setLoading(false);
        }
    };

    // Sign in to Supabase with the entered email and password.
    const handleConnect = async () => {
        setSaving(true);
        try {
            const res = await apiFetch({
                path: CONNECTION_PATH,
                method: 'POST',
                data: { email, password },
            });

            setConnected(res.data.connected);
            setConnectedEmail(res.data.email || '');
            setEnvironment(res.data.environment || '');
            setPassword('');
            showSuccess(__('Connected.', 'atria-connector'));
        } catch (err) {
            showError(err.message || __('Failed to connect. Please try again.', 'atria-connector'));
        } finally {
            setSaving(false);
        }
    };

    const canConnect = '' !== email && '' !== password && !saving;

    return (
        <Layout
            title={__('Settings', 'atria-connector')}
            description={__('Connect this site to Atria and configure connector settings.', 'atria-connector')}
            actions={loading ? <Skeleton className="atria-connector-skeleton-pill" /> : <ConnectionBadge connected={connected} environment={environment} />}
        >
            {/* Snackbar */}
            {snackbar && (
                <Snackbar
                    onDismiss={() => setSnackbar(null)}
                    className={`atria-connector-snackbar ${snackbar.type === 'error' ? 'snackbar-error' : ''}`}
                >
                    {snackbar.message}
                </Snackbar>
            )}

            {/* Connection */}
            <Card className="atria-connector-card">
                <CardBody>
                    <h2 className="atria-connector-h2">{__('Connection', 'atria-connector')}</h2>
                    <p className="atria-connector-muted mb-6">
                        {__('Sign in with the store account to connect this site.', 'atria-connector')}
                    </p>

                    {loading && (
                        <div className="max-w-xl">
                            <Skeleton className="atria-connector-skeleton-line w-[60px]" />
                            <Skeleton className="h-[46px] mb-4" />
                            <Skeleton className="atria-connector-skeleton-line w-[80px]" />
                            <Skeleton className="h-[46px] mb-4" />
                            <Skeleton className="h-[40px] w-[100px] mb-0" />
                        </div>
                    )}

                    {/* Sign in form. Only usable while disconnected. */}
                    {!loading && (
                        <div className="max-w-xl">
                            {connected && (
                                <p className="mb-4">
                                    {createInterpolateElement(
                                        sprintf(
                                            /* translators: %s: account email. */
                                            __('Connected as <strong>%s</strong>.', 'atria-connector'),
                                            connectedEmail
                                        ),
                                        { strong: <strong /> }
                                    )}
                                </p>
                            )}

                                                        <CustomInput
                                label={__('Email', 'atria-connector')}
                                type="email"
                                value={email}
                                onChange={setEmail}
                                disabled={connected || saving}
                            />
                            <CustomInput
                                label={__('Password', 'atria-connector')}
                                type="password"
                                autoComplete="current-password"
                                value={connected ? '' : password}
                                placeholder={connected ? '••••••••' : ''}
                                onChange={setPassword}
                                disabled={connected || saving}
                            />
                            {!connected && (
                                <Button
                                    variant="primary"
                                    disabled={!canConnect}
                                    onClick={handleConnect}
                                    className="atria-connector-button flex items-center gap-2"
                                >
                                    {saving
                                        ? __('Connecting...', 'atria-connector')
                                        : __('Connect', 'atria-connector')
                                    }
                                    {saving && <Spinner style={{ width: 16, height: 16, margin: 0 }} />}
                                </Button>
                            )}
                        </div>
                    )}
                </CardBody>
            </Card>

            {/* Bulk sync */}
            <BulkSync loading={loading} connected={connected} showSuccess={showSuccess} showError={showError} />
        </Layout>
    );
};

export default Settings;
