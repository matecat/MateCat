// Shared by public/js/utils/theme.js and vite.config.mjs, which inlines
// THEME_BOOT_SCRIPT in every page <head>. Plain constants only: the Vite
// config loads this file at build time.

export const THEME_STORAGE_KEY = 'matecat-theme'
export const DARK_QUERY = '(prefers-color-scheme: dark)'

// Sets data-theme="dark" before the first paint when the stored preference
// resolves to dark; with nothing stored the page stays light. Must agree with
// getThemePreference/resolveTheme in theme.js (theme.test.js checks it).
export const THEME_BOOT_SCRIPT = `(function(){try{var p=localStorage.getItem('${THEME_STORAGE_KEY}');if(p==='dark'||(p==='system'&&window.matchMedia&&window.matchMedia('${DARK_QUERY}').matches)){document.documentElement.setAttribute('data-theme','dark')}}catch(e){}})()`
