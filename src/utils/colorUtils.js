/**
 * Color utility functions for consistent background color handling across widgets.
 *
 * Nextcloud CSS variable reference, measured against a running instance rather
 * than assumed from the variable names:
 * - --color-primary-element: the main theme color (dark blue), needs white text
 * - --color-primary-element-light: a light tint of the theme color, needs dark text
 * - --color-primary: alias for primary-element
 * - --color-error: #FFE7E7, a pale pink BACKGROUND tint, needs dark text
 * - --color-success: #D8F3DA, a pale green tint, needs dark text
 * - --color-warning: #FFEEC5, a pale amber tint, needs dark text
 * - --color-background-hover: light gray hover, needs dark text
 * - --color-background-dark: slightly darker gray, needs dark text
 *
 * The three status colours are the trap: their names suggest the saturated
 * red/green/amber that --color-*-text is drawn in, but the variables themselves
 * are the pale backgrounds those texts sit ON. White text on them measures
 * 1.15-1.18:1 -- invisible -- against 13.5:1 for dark text. Nextcloud ships the
 * matching --color-error-text / -success-text / -warning-text for the foreground.
 */

/**
 * Dark background colors that require light/white text.
 */
export const DARK_BACKGROUNDS = [
  'var(--color-primary-element)',
  'var(--color-primary)',
];

/**
 * Light background colors that require dark text.
 * These are explicitly "light" backgrounds, distinct from the default page background.
 */
export const LIGHT_BACKGROUNDS = [
  'var(--color-primary-element-light)',
  'var(--color-background-hover)',
  'var(--color-background-dark)',
  'var(--color-error)',
  'var(--color-success)',
  'var(--color-warning)',
];

/**
 * Check if a background color is considered "dark" and requires light text
 * @param {string} color - CSS color value (typically a CSS variable)
 * @returns {boolean} - True if the color is dark and needs white/light text
 */
export function isDarkBackground(color) {
  return DARK_BACKGROUNDS.includes(color);
}

/**
 * Check if a background color is a known light tint (not transparent/default)
 * @param {string} color - CSS color value
 * @returns {boolean}
 */
export function isLightBackground(color) {
  return LIGHT_BACKGROUNDS.includes(color);
}

/**
 * Get the effective background color for a widget
 * Widget's own backgroundColor takes precedence over row backgroundColor
 * @param {string} widgetBg - Widget's backgroundColor
 * @param {string} rowBg - Row's backgroundColor
 * @returns {string} - The effective background color to use
 */
export function getEffectiveBackgroundColor(widgetBg, rowBg) {
  return widgetBg || rowBg || '';
}

/**
 * The foreground colour a widget title needs on a given background.
 *
 * Nextcloud ships a matching --color-*-text for every tint listed above; the
 * mapping is that pairing and nothing more. An unknown background (including
 * the default, '') returns null, which means "inherit" — the stylesheet's own
 * --color-main-text then applies, so a caller can bind the result and let the
 * CSS decide when there is nothing to override.
 *
 * @param {string} backgroundColor - The effective background, from getEffectiveBackgroundColor
 * @returns {string|null} - A CSS colour value, or null to inherit
 */
export function titleColorFor(backgroundColor) {
  const pairings = {
    'var(--color-primary-element)': 'var(--color-primary-element-text)',
    'var(--color-primary)': 'var(--color-primary-element-text)',
    'var(--color-primary-element-light)': 'var(--color-primary-element-light-text)',
    'var(--color-error)': 'var(--color-error-text)',
    'var(--color-warning)': 'var(--color-warning-text)',
    'var(--color-success)': 'var(--color-success-text)',
    'var(--color-background-dark)': 'var(--color-main-text)',
    'var(--color-background-hover)': 'var(--color-main-text)',
  };
  return pairings[backgroundColor] || null;
}

/**
 * The same pairing as an inline style object, ready to bind to :style.
 *
 * @param {string} widgetBg - Widget's own backgroundColor
 * @param {string} rowBg - The row's backgroundColor
 * @returns {object} - { color } or {} when the background needs no override
 */
export function titleStyleFor(widgetBg, rowBg) {
  const color = titleColorFor(getEffectiveBackgroundColor(widgetBg, rowBg));
  return color ? { color } : {};
}

/**
 * The text colour that meets WCAG 2.1 AA on an arbitrary background colour: black or
 * white, whichever contrasts more, by WCAG relative luminance (IntraVox#65 — a calendar
 * badge's background is the calendar's own colour, so no CSS variable pairs with it).
 * 0.179 is the luminance where black and white contrast equally, so the pick always
 * passes 4.5:1. An 8-digit colour's alpha is ignored; a form other than 3 or 6 hex
 * digits after '#' returns '' for the stylesheet's own colour to stand.
 *
 * @param {string} color - A '#'-prefixed hex colour, as the calendar service sanitizes
 * @returns {string} - '#000000' or '#ffffff', or '' when $color is not a hex colour
 */
export function textColorOn(color) {
  let hex = color.slice(1);
  if (hex.length === 8) {
    hex = hex.slice(0, 6);
  }
  if (hex.length === 3) {
    hex = hex.replace(/./g, (digit) => digit + digit);
  }
  if (hex.length !== 6) {
    return '';
  }
  const channel = (pair) => {
    const value = parseInt(pair, 16) / 255;
    return value <= 0.03928 ? value / 12.92 : Math.pow((value + 0.055) / 1.055, 2.4);
  };
  const luminance = 0.2126 * channel(hex.slice(0, 2))
    + 0.7152 * channel(hex.slice(2, 4))
    + 0.0722 * channel(hex.slice(4, 6));
  return luminance > 0.179 ? '#000000' : '#ffffff';
}
