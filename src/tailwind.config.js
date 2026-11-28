import forms from '@tailwindcss/forms';
import defaultTheme from 'tailwindcss/defaultTheme';
import defaultColors from 'tailwindcss/colors';
import plugin from 'tailwindcss/plugin';

// The one palette. `gray` (cool ink) and `indigo` (gold) replace Tailwind's, so the utility names stay.
const gray = {
    50: '#f2f0e8',
    100: '#eae8e1',
    200: '#dbdee4',
    300: '#c4cbd4',
    400: '#a5adb9',
    500: '#667080',
    600: '#535d6d',
    700: '#3b4555',
    800: '#2b3442',
    900: '#1b2029',
    950: '#0d1015',
};

const indigo = {
    50: '#fdf8e8',
    100: '#faedc2',
    200: '#f5dc8a',
    300: '#ffd987',
    400: '#e9b64e',
    500: '#d4961a',
    600: '#b97a12',
    700: '#965d12',
    800: '#7a4a15',
    900: '#653d16',
    950: '#3d240c',
};

const { amber, green, sky, teal, violet } = defaultColors;

// Theme roles, light then dark. app.css and the views read them only as CSS variables
// (`var(--surface)`) or the semantic utilities below (`bg-surface`, `text-ink-secondary`).
const roles = {
    light: {
        background: '#f7f6f2',
        surface: '#ffffff',
        'surface-elevated': '#f3f2ed',
        'surface-inset': '#f8f7f4',
        'surface-sunken': gray[100],
        border: '#dadde2',
        'border-control': '#808996',
        text: gray[900],
        'text-label': gray[700],
        'text-secondary': gray[600],
        'text-muted': gray[500],
        primary: indigo[400],
        'primary-highlight': indigo[300],
        'accent-text': '#80530f',
        'accent-surface': indigo[50],
        success: '#06734f',
        'success-surface': green[50],
        'success-border': green[200],
        danger: '#b42536',
        warning: amber[700],
        'warning-surface': amber[50],
        'warning-border': amber[300],
        focus: '#936218',
        'chart-grid': '#525e721f',
        'chart-accent': '#966115',
        'chart-average': '#8a6b20',
        'chart-buy': sky[700],
        'chart-forever': teal[600],
        'chart-classic': violet[600],
    },
    dark: {
        background: gray[950],
        surface: gray[900],
        'surface-elevated': '#222a35',
        'surface-inset': '#131820',
        'surface-sunken': gray[950],
        border: gray[800],
        'border-control': '#626f81',
        text: gray[50],
        'text-label': gray[300],
        'text-secondary': gray[400],
        'text-muted': '#929dac',
        primary: indigo[400],
        'primary-highlight': indigo[300],
        'accent-text': indigo[300],
        'accent-surface': '#2b261f',
        success: '#4fd3a0',
        'success-surface': 'rgb(20 83 45 / 0.3)',
        'success-border': green[800],
        danger: '#f07878',
        warning: amber[400],
        'warning-surface': 'rgb(120 53 15 / 0.2)',
        'warning-border': amber[700],
        focus: indigo[300],
        'chart-grid': '#a5adb926',
        'chart-accent': indigo[400],
        'chart-average': indigo[300],
        'chart-buy': sky[400],
        'chart-forever': teal[400],
        'chart-classic': violet[400],
    },
};

const vars = (set) => Object.fromEntries(Object.entries(set).map(([k, v]) => [`--${k}`, v]));
const v = (name) => `var(--${name})`;

/** @type {import('tailwindcss').Config} */
export default {
    // Class-based: the theme toggle (light / dark) sets `dark` on <html>.
    darkMode: 'class',

    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
    ],

    theme: {
        extend: {
            screens: { xs: '480px' },
            // Self-hosted variable fonts (@fontsource, bundled by Vite): nothing third-party at runtime.
            fontFamily: {
                sans: ['"Inter Variable"', ...defaultTheme.fontFamily.sans],
                mono: ['"JetBrains Mono Variable"', ...defaultTheme.fontFamily.mono],
            },

            colors: {
                gray,
                indigo,
                // Semantic roles: they follow the theme, so views need no `dark:` twin.
                canvas: v('background'),
                surface: { DEFAULT: v('surface'), elevated: v('surface-elevated'), inset: v('surface-inset'), sunken: v('surface-sunken') },
                line: { DEFAULT: v('border'), control: v('border-control') },
                ink: { DEFAULT: v('text'), label: v('text-label'), secondary: v('text-secondary'), muted: v('text-muted') },
                accent: { DEFAULT: v('primary'), highlight: v('primary-highlight'), text: v('accent-text'), surface: v('accent-surface') },
                success: { DEFAULT: v('success'), surface: v('success-surface'), border: v('success-border') },
                danger: v('danger'),
                warning: { DEFAULT: v('warning'), surface: v('warning-surface'), border: v('warning-border') },
            },

            boxShadow: {
                card: '0 1px 0 0 rgb(255 255 255 / 0.03) inset, 0 1px 2px 0 rgb(0 0 0 / 0.25)',
            },
        },
    },

    plugins: [
        forms,
        plugin(({ addBase }) => addBase({
            ':root': { 'color-scheme': 'light', ...vars(roles.light) },
            '.dark': { 'color-scheme': 'dark', ...vars(roles.dark) },
        })),
    ],
};
