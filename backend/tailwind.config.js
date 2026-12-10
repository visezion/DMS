/** @type {import('tailwindcss').Config} */
export default {
    // dark: utilities follow the dashboard theme toggle (data-theme on <html>), not the operating system colour scheme.
    darkMode: ['selector', '[data-theme="dark"]'],
    content: [
        './resources/**/*.blade.php',
        './resources/**/*.js',
        './resources/**/*.vue',
    ],
    theme: {
        extend: {
            fontFamily: {
                sans: ['system-ui', '-apple-system', 'Segoe UI', 'Roboto', 'Helvetica Neue', 'Arial', 'sans-serif'],
                mono: ['ui-monospace', 'SFMono-Regular', 'Menlo', 'Consolas', 'monospace'],
            },
            colors: {
                ink: '#0f172a',
                skyline: 'var(--brand-primary)',
                ember: '#f97316',
                leaf: '#16a34a',
                mist: '#e2e8f0',
            },
            boxShadow: {
                glow: '0 20px 60px rgba(14,165,233,.25)',
            },
        },
    },
    plugins: [],
};
