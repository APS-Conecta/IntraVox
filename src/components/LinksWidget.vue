<template>
  <div class="links-widget" :style="getContainerStyle()">
    <!-- A one-row block is a navigation landmark with a list per group; in the grid
         layouts the group and cell wrappers take no box of their own. -->
    <component
      :is="isRowLayout ? 'nav' : 'div'"
      v-if="widget.items && widget.items.length > 0"
      :class="isRowLayout ? 'links-row' : 'links-grid'"
      :style="isRowLayout ? null : getGridStyle()"
      :aria-label="isRowLayout ? widget.title || t('intravox', 'Links') : null"
    >
      <div v-for="(group, groupIndex) in groups" :key="groupIndex" class="links-group">
        <span v-if="group.name" :id="`links-group-${$.uid}-${groupIndex}`" class="links-group-name">{{ group.name }}</span>
        <component
          :is="isRowLayout ? 'ul' : 'div'"
          class="links-group-items"
          :aria-labelledby="group.name ? `links-group-${$.uid}-${groupIndex}` : null"
        >
          <component
            :is="isRowLayout ? 'li' : 'div'"
            v-for="(link, index) in group.items"
            :key="link.uniqueId || link.url || `link-${index}`"
            class="links-cell"
          >
            <a
              :href="getLinkUrl(link)"
              :target="getLinkTarget(link)"
              :rel="getLinkTarget(link) === '_blank' ? 'noopener noreferrer' : ''"
              class="link-item"
              :class="[getLinkItemClass(link), { 'link-item--tile': isTileLayout || isRowLayout }]"
              :style="getLinkStyle(link)"
              @click="handleLinkClick($event, link)"
            >
              <component
                v-if="link.icon"
                :is="linkIcon(link.icon)"
                :size="isTileLayout || isRowLayout ? 36 : 24"
                class="link-icon"
              />
              <span v-if="isTileLayout && link.title && link.text" class="link-tile-content">
                <span class="link-tile-title" v-html="sanitizeHtml(link.title)"></span>
                <span class="link-tile-subtitle" v-html="sanitizeHtml(link.text)"></span>
              </span>
              <span v-else class="link-text" v-html="sanitizeHtml(link.text || link.title)"></span>
            </a>
          </component>
        </component>
      </div>
    </component>
    <div v-else class="empty-links-placeholder">
      <ViewGrid :size="32" />
      <p>{{ t('intravox', 'No links configured. Click the edit button to add links.') }}</p>
    </div>
  </div>
</template>

<script>
import { translate } from '@nextcloud/l10n';
import { generateUrl } from '@nextcloud/router';
import { markdownToHtml } from '../utils/markdownSerializer.js';
import { isDarkBackground, getEffectiveBackgroundColor } from '../utils/colorUtils.js';

import ViewGrid from 'vue-material-design-icons/ViewGrid.vue';
import { linkIcon } from './linkIcons.js';

export default {
  name: 'LinksWidget',
  components: {
    ViewGrid
  },
  props: {
    widget: {
      type: Object,
      required: true
    },
    rowBackgroundColor: {
      type: String,
      default: ''
    }
  },
  emits: ['navigate'],
  computed: {
    effectiveBackgroundColor() {
      return getEffectiveBackgroundColor(this.widget.backgroundColor, this.rowBackgroundColor);
    },
    isTileLayout() {
      return this.widget.layout === 'tiles';
    },
    isRowLayout() {
      return this.widget.layout === 'row';
    },
    // A one-row block's links by group, each group where its first link stands.
    groups() {
      if (!this.isRowLayout) {
        return [{ name: '', items: this.widget.items }];
      }
      const groups = new Map();
      for (const link of this.widget.items) {
        const name = link.group || '';
        if (!groups.has(name)) groups.set(name, []);
        groups.get(name).push(link);
      }
      return [...groups].map(([name, items]) => ({ name, items }));
    },
  },
  methods: {
    linkIcon,
    t(app, text, vars) {
      return translate(app, text, vars);
    },
    sanitizeHtml(content) {
      if (!content) return '';
      // Use the markdown serializer to convert markdown to HTML
      return markdownToHtml(content);
    },
    getLinkItemClass(link) {
      // Individual link background takes precedence
      const linkBg = link.backgroundColor;
      if (linkBg) {
        if (isDarkBackground(linkBg)) {
          return 'link-item--bg-dark';
        }
        return 'link-item--bg-light';
      }

      // No individual link background → blend into container/row background
      const containerBg = this.effectiveBackgroundColor;

      if (isDarkBackground(containerBg)) {
        // Dark container → transparent links with white text
        return 'link-item--bg-on-dark';
      }

      // Default: transparent links that blend into their background
      return 'link-item--bg-transparent';
    },
    getContainerStyle() {
      const style = {};
      if (this.widget.backgroundColor) {
        style.backgroundColor = this.widget.backgroundColor;
        style.padding = '20px';
        style.borderRadius = 'var(--border-radius-large)';
      }
      return style;
    },
    getGridStyle() {
      const columns = this.widget.columns || 2;
      const minWidth = Math.floor(100 / columns);
      return {
        gridTemplateColumns: `repeat(auto-fill, minmax(max(100px, calc(${minWidth}% - 12px)), 1fr))`
      };
    },
    getLinkStyle(link) {
      const style = {};
      if (link.backgroundColor) {
        style.backgroundColor = link.backgroundColor;
      }
      return style;
    },
    getLinkUrl(link) {
      // If link has a uniqueId (internal page), return hash URL
      if (link.uniqueId) {
        return `#${link.uniqueId}`;
      }
      // A path to an app is written below Nextcloud's own address, wherever it lives
      if (link.url?.startsWith('/apps/')) {
        return generateUrl(link.url);
      }
      // Otherwise return the external URL
      return link.url || '#';
    },
    getLinkTarget(link) {
      if (this.isInternalLink(link)) {
        return '_self';
      }
      return link.target || '_blank';
    },
    isInternalLink(link) {
      // Check if it's an internal navigation link (has uniqueId or URL starts with #)
      if (link.uniqueId) {
        return true;
      }
      return link.url && link.url.startsWith('#') && link.url.length > 1;
    },
    handleLinkClick(event, link) {
      // If it's an internal link, prevent default and emit navigate event
      if (this.isInternalLink(link)) {
        event.preventDefault();
        event.stopPropagation();
        // Get the pageId from uniqueId or from URL hash
        const pageId = link.uniqueId || link.url.substring(1);
        this.$emit('navigate', pageId);
      }
      // For other links, the default behavior (the link's target) will happen
    }
  }
};
</script>

<style scoped>
.links-widget {
  width: 100%;
  margin: 12px 0;
}

.links-grid {
  display: grid;
  gap: 12px;
  grid-template-columns: repeat(2, 1fr);
}

/* Grid layouts: the wrappers of a link take no box */
.links-grid .links-group,
.links-grid .links-group-items,
.links-grid .links-cell {
  display: contents;
}

/* One row: the groups side by side, scrolling sideways inside the block when they do not fit */
.links-row {
  display: flex;
  gap: 16px;
  max-width: 100%;
  overflow-x: auto;
  /* Room for the focus outline, which the scroll box would otherwise cut */
  padding: 4px;
}

.links-group-name {
  display: block;
  margin-bottom: 4px;
  color: var(--color-text-maxcontrast);
  font-size: 13px;
  white-space: nowrap;
}

.links-row .links-group-items {
  display: flex;
  gap: 8px;
  margin: 0;
  padding: 0;
  list-style: none;
}

.links-row .links-cell {
  display: flex;
}

.links-row .link-item--tile {
  min-width: 80px;
  min-height: 80px;
  padding: 12px 4px;
}

.links-row .link-text {
  white-space: nowrap;
}

/* Base link-item styles */
.link-item {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 16px;
  min-width: 0;
  border: 1px solid var(--color-border);
  border-radius: var(--border-radius-container-large);
  color: var(--color-main-text);
  text-decoration: none;
  transition: background 0.2s, border-color 0.2s, box-shadow 0.2s;
  cursor: pointer;
}

.link-icon {
  flex-shrink: 0;
  color: var(--color-primary-element);
}

/* Transparent — default: blends into container/row background */
.link-item--bg-transparent {
  background: transparent;
}

.link-item--bg-transparent:hover {
  background: rgba(0, 0, 0, 0.04);
  border-color: var(--color-primary-element);
  box-shadow: 0 2px 6px rgba(0, 0, 0, 0.06);
}

/* On dark container — transparent links with white text/icons */
.link-item--bg-on-dark {
  background: transparent;
  border-color: rgba(255, 255, 255, 0.2);
  color: var(--color-primary-element-text);
}

.link-item--bg-on-dark .link-icon {
  color: rgba(255, 255, 255, 0.85);
}

.link-item--bg-on-dark:hover {
  background: rgba(255, 255, 255, 0.12);
  border-color: rgba(255, 255, 255, 0.4);
  color: var(--color-primary-element-text);
  box-shadow: 0 2px 6px rgba(0, 0, 0, 0.15);
}

.link-item--bg-on-dark:hover .link-icon {
  color: var(--color-primary-element-text);
}

/* Explicit light background — individual link set to Light */
.link-item--bg-light {
  background: var(--color-background-hover);
  border-color: var(--color-border);
  color: var(--color-main-text);
}

.link-item--bg-light .link-icon {
  color: var(--color-primary-element);
}

.link-item--bg-light:hover {
  background: var(--color-primary-element-light);
  border-color: var(--color-primary-element);
  box-shadow: 0 2px 6px rgba(0, 0, 0, 0.08);
}

/* Explicit dark background — individual link set to Primary */
.link-item--bg-dark {
  background: var(--color-primary-element);
  border-color: var(--color-primary-element);
  color: var(--color-primary-element-text);
}

.link-item--bg-dark .link-icon {
  color: rgba(255, 255, 255, 0.85);
}

.link-item--bg-dark:hover {
  filter: brightness(1.1);
  box-shadow: 0 2px 6px rgba(0, 0, 0, 0.15);
}

.link-item--bg-dark:hover .link-icon {
  color: var(--color-primary-element-text);
}

/* Tile layout — centered icon above text */
.link-item--tile {
  flex-direction: column;
  text-align: center;
  padding: 20px 12px;
  min-height: 100px;
  justify-content: center;
  gap: 8px;
}

.link-item--tile .link-icon {
  margin-bottom: 4px;
}

.link-tile-content {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.link-tile-title {
  font-weight: 600;
  font-size: 14px;
  overflow-wrap: break-word;
  word-break: break-word;
}

.link-tile-subtitle {
  font-size: 12px;
  opacity: 0.7;
  overflow-wrap: break-word;
  word-break: break-word;
}

.link-text {
  font-weight: 500;
  font-size: 14px;
  min-width: 0;
  overflow-wrap: break-word;
  word-break: break-word;
}

/* Empty placeholder */
.empty-links-placeholder {
  text-align: center;
  padding: 40px 20px;
  background: var(--color-background-hover);
  border: 2px dashed var(--color-border);
  border-radius: var(--border-radius-large);
  color: var(--color-text-maxcontrast);
}

.empty-links-placeholder svg {
  margin-bottom: 10px;
  color: var(--color-text-maxcontrast);
}

.empty-links-placeholder p {
  margin: 0;
  font-size: 14px;
}

/* Mobile responsiveness */
@media (max-width: 768px) {
  .links-grid {
    grid-template-columns: 1fr !important;
  }

  .links-grid:has(.link-item--tile) {
    grid-template-columns: repeat(2, 1fr) !important;
  }

  .link-item {
    padding: 14px;
  }

  .link-item--tile {
    padding: 16px 8px;
    min-height: 80px;
  }
}
</style>
