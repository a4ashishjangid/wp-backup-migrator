import { render } from '@wordpress/element';
import { sprintf } from '@wordpress/i18n';
import App from './App';
import './index.css';

// Ensure window.sprintf references the official WordPress i18n sprintf function for any global consumers
if (typeof window !== 'undefined' && !window.sprintf) {
    window.sprintf = sprintf;
}

document.addEventListener('DOMContentLoaded', () => {
    const rootElement = document.getElementById('wbm-admin-root');
    if (rootElement) {
        render(<App />, rootElement);
    }
});
