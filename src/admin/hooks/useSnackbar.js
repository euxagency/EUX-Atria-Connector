import { useState, useEffect } from '@wordpress/element';

const useSnackbar = () => {
    const [snackbar, setSnackbar] = useState(null);

    const showSuccess = (msg) => setSnackbar({ message: msg, type: 'success' });
    const showError   = (msg) => setSnackbar({ message: msg, type: 'error' });

    useEffect(() => {
        if (!snackbar) return;
        const t = setTimeout(() => setSnackbar(null), snackbar.type === 'error' ? 5000 : 3000);
        return () => clearTimeout(t);
    }, [snackbar]);

    return { snackbar, setSnackbar, showSuccess, showError };
};

export default useSnackbar;