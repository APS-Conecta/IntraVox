<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
  <div v-if="items.length" class="app-block-widget">
    <h3 v-if="widget.title" class="app-block-title">{{ widget.title }}</h3>

    <ul class="app-block-list">
      <li v-for="item in items" :key="`${item.link} ${item.title}`" class="app-block-item">
        <component :is="item.link ? 'a' : 'div'" :href="item.link || undefined" class="app-block-item-link">
          <img v-if="item.iconUrl" :src="item.iconUrl" alt="" class="app-block-item-icon" loading="lazy" decoding="async">
          <span class="app-block-item-title">{{ item.title }}</span>
        </component>
        <span v-if="item.subtitle" class="app-block-item-subtitle">{{ item.subtitle }}</span>
      </li>
    </ul>
  </div>
</template>

<script>
import { generateUrl } from '@nextcloud/router';
import axios from '@nextcloud/axios';

export default {
  name: 'AppBlockWidget',
  props: {
    widget: {
      type: Object,
      required: true,
    },
  },
  data() {
    return {
      // The widget's items, as the server answered them; empty until its own
      // request settles, which keeps the block off the page until then.
      items: [],
    };
  },
  mounted() {
    // The page renders first; the app block loads its items on its own
    // request afterwards, so a slow app never holds up the page (spec
    // IntraVox#34 «App block»), like the news widget.
    if (typeof requestIdleCallback === 'function') {
      requestIdleCallback(() => this.fetchItems());
    } else {
      this.fetchItems();
    }
  },
  methods: {
    async fetchItems() {
      try {
        const response = await axios.get(
          generateUrl(`/apps/intravox/api/app-block/${encodeURIComponent(this.widget.widgetId)}`),
          { params: { count: this.widget.count } },
        );
        this.items = response.data.items || [];
      } catch {
        // A block that cannot load stays hidden: the page never shows an
        // error frame for an app block (spec IntraVox#34, story 8).
        this.items = [];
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
}
</style>
