<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
  <div v-if="shown" class="app-block-widget">
    <h3 v-if="widget.title" class="app-block-title">{{ widget.title }}</h3>

    <ul v-if="items.length" class="app-block-list">
      <li v-for="item in items" :key="`${item.link} ${item.title}`" class="app-block-item">
        <component :is="item.link ? 'a' : 'div'" :href="item.link || undefined" class="app-block-item-link">
          <img v-if="item.iconUrl" :src="item.iconUrl" alt="" class="app-block-item-icon" loading="lazy" decoding="async">
          <span class="app-block-item-title">{{ item.title }}</span>
        </component>
        <span v-if="item.subtitle" class="app-block-item-subtitle" :title="item.subtitle">{{ item.subtitle }}</span>
      </li>
    </ul>
    <p v-else-if="emptyText" class="app-block-empty">{{ emptyText }}</p>

    <div v-if="buttons.length" class="app-block-buttons">
      <a v-for="button in buttons" :key="button.text" :href="button.link" class="app-block-button">{{ button.text }}</a>
    </div>

    <a v-if="url" :href="url" class="app-block-open">{{ openLabel }}</a>
  </div>
</template>

<script>
import { generateUrl } from '@nextcloud/router';
import { translate as t } from '@nextcloud/l10n';
import axios from '@nextcloud/axios';

// The most one block's request may take before the block gives up and stays hidden
// (spec IntraVox#34 «App block»).
const REQUEST_LIMIT_MS = 10000;

export default {
  name: 'AppBlockWidget',
  props: {
    widget: {
      type: Object,
      required: true,
    },
  },
  emits: ['shown'],
  data() {
    return {
      // What the server answered for the widget; empty until its own request
      // settles, which keeps the block off the page until then.
      items: [],
      emptyText: '',
      title: '',
      url: '',
      buttons: [],
    };
  },
  computed: {
    shown() {
      return Boolean(this.items.length || this.emptyText || this.url || this.buttons.length);
    },
    openLabel() {
      // Vue escapes the text itself, so the title goes in unescaped.
      return t('intravox', 'Open {name}', { name: this.title }, undefined, { escape: false });
    },
  },
  watch: {
    // Told at once as well: a block back on the page is hidden until its new answer.
    shown: {
      immediate: true,
      handler(shown) {
        this.$emit('shown', shown);
      },
    },
  },
  mounted() {
    // The page renders first; the app block loads its items on its own request, so a slow app
    // never holds it up (spec IntraVox#34 «App block»). The browser may give no idle period
    // for seconds, so the request has a deadline.
    if (typeof requestIdleCallback === 'function') {
      requestIdleCallback(() => this.fetchItems(), { timeout: 2000 });
    } else {
      this.fetchItems();
    }
  },
  methods: {
    async fetchItems() {
      try {
        const response = await axios.get(
          generateUrl(`/apps/intravox/api/app-block/${encodeURIComponent(this.widget.widgetId)}`),
          { params: { count: this.widget.count }, timeout: REQUEST_LIMIT_MS },
        );
        const { items = [], emptyText = '', title = '', url = '', buttons = [] } = response.data;
        Object.assign(this, { items, emptyText, title, url, buttons });
      } catch {
        // A block that cannot load stays hidden: nothing is set, so the page
        // never shows an error frame for an app block (spec IntraVox#34, story 8).
      }
    },
  },
};
</script>

<style scoped>
.app-block-widget {
  width: 100%;
  min-width: 0;
  margin: 12px 0;
}

.app-block-title {
  margin: 0 0 12px 0;
  font-size: 18px;
  font-weight: 600;
  color: var(--color-main-text);
}

.app-block-list {
  margin: 0;
  padding: 0;
  list-style: none;
}

.app-block-item {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding: 8px 0;
  border-bottom: 1px solid var(--color-border);
}

.app-block-item:last-child {
  border-bottom: none;
}

.app-block-item-link {
  display: flex;
  align-items: center;
  gap: 8px;
  min-height: 44px;
  text-decoration: none;
}

a.app-block-item-link:hover .app-block-item-title,
a.app-block-item-link:focus-visible .app-block-item-title {
  text-decoration: underline;
}

.app-block-item-icon {
  width: 32px;
  height: 32px;
  flex-shrink: 0;
  object-fit: contain;
}

.app-block-item-title {
  color: var(--color-main-text);
}

.app-block-item-subtitle {
  padding-left: 40px;
  color: var(--color-text-maxcontrast);
  overflow: hidden;
  display: -webkit-box;
  overflow-wrap: anywhere;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
}

.app-block-empty {
  margin: 0;
  padding: 8px 0;
  color: var(--color-text-maxcontrast);
}

.app-block-buttons {
  display: flex;
  flex-wrap: wrap;
  column-gap: 16px;
  overflow-wrap: anywhere;
}

.app-block-button,
.app-block-open {
  display: inline-flex;
  align-items: center;
  min-height: 44px;
  font-weight: 600;
  color: var(--color-main-text);
  text-decoration: underline;
}
</style>
