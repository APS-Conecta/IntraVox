// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

/** How the browser names the open page: its address and its meta tags. */

/**
 * pushState, because a write to location.hash fires hashchange, which picks the page a
 * second time, possibly while its edit lock is pending.
 */
export function showPageInUrl(pageId) {
  const hash = `#${pageId}`;
  if (window.location.hash !== hash) window.history.pushState(null, '', hash);
}

export function updateMetaTag(property, content, attrName = 'property') {
  let meta = document.querySelector(`meta[${attrName}="${property}"]`);
  if (!meta) {
    meta = document.createElement('meta');
    meta.setAttribute(attrName, property);
    document.head.appendChild(meta);
  }
  meta.setAttribute('content', content);
}
