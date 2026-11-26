import { render } from '@wordpress/element';

import Settings from './components/Settings';
import SyncActivity from './components/SyncActivity';

import './css/atria-connector-admin-app.css';

const PAGES = {
  settings: Settings,
  'sync-activity': SyncActivity,
};

document.addEventListener('DOMContentLoaded', () => {
  const container = document.getElementById('atria-connector-admin-app');
  if (container) {
    const Page = PAGES[container.dataset.page] || Settings;
    render(<Page />, container);
  }
});
