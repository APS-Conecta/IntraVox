<template>
  <nav class="intravox-navigation" :aria-label="t('intravox', 'Main menu')">
    <!-- De structuur-toggle staat in beide weergaven op breadcrumb-niveau
         (App.vue / PublicPageView.vue), niet meer in de navigatiebalk. -->

    <!-- Mobile hamburger menu -->
    <div class="mobile-nav">
      <NcActions>
        <template #icon>
          <Menu :size="20" />
        </template>
        <template v-for="item in items" :key="getItemKey(item)">
          <!-- Top level items with children -->
          <template v-if="item.children && item.children.length > 0">
            <!-- Title navigates, chevron expands -->
            <NcActionButton v-current="ariaCurrent(item)" v-expanded="isMobileItemExpanded(getItemKey(item))" @click="handleMobileItemClick(item)">
              <template #icon>
                <span class="mobile-expand-btn" @click.stop="toggleMobileItem(getItemKey(item))">
                  <ChevronRight v-if="!isMobileItemExpanded(getItemKey(item))" :size="20" />
                  <ChevronDown v-else :size="20" />
                </span>
              </template>
              {{ decodeHtmlEntities(item.title) }}
            </NcActionButton>

            <!-- Level 2 items -->
            <template v-if="isMobileItemExpanded(getItemKey(item))">
              <template v-for="child in item.children" :key="getItemKey(child)">
                <!-- Level 2 with children -->
                <NcActionButton v-if="child.children && child.children.length > 0"
                               v-current="ariaCurrent(child)" v-expanded="isMobileItemExpanded(getItemKey(child))" @click="handleMobileItemClick(child)"
                               class="mobile-nav-level-2">
                  <template #icon>
                    <span class="mobile-expand-btn" @click.stop="toggleMobileItem(getItemKey(child))">
                      <ChevronRight v-if="!isMobileItemExpanded(getItemKey(child))" :size="20" />
                      <ChevronDown v-else :size="20" />
                    </span>
                  </template>
                  {{ decodeHtmlEntities(child.title) }}
                </NcActionButton>

                <!-- Level 2 without children -->
                <NcActionButton v-else
                               v-current="ariaCurrent(child)" @click="handleItemClick(child)"
                               class="mobile-nav-level-2">
                  {{ decodeHtmlEntities(child.title) }}
                </NcActionButton>

                <!-- Level 3 items -->
                <template v-if="child.children && child.children.length > 0 && isMobileItemExpanded(getItemKey(child))">
                  <!-- Level 3 with children -->
                  <template v-for="grandchild in child.children" :key="getItemKey(grandchild)">
                    <NcActionButton v-if="grandchild.children && grandchild.children.length > 0"
                                   v-current="ariaCurrent(grandchild)" v-expanded="isMobileItemExpanded(getItemKey(grandchild))" @click="handleMobileItemClick(grandchild)"
                                   class="mobile-nav-level-3">
                      <template #icon>
                        <span class="mobile-expand-btn" @click.stop="toggleMobileItem(getItemKey(grandchild))">
                          <ChevronRight v-if="!isMobileItemExpanded(getItemKey(grandchild))" :size="20" />
                          <ChevronDown v-else :size="20" />
                        </span>
                      </template>
                      {{ decodeHtmlEntities(grandchild.title) }}
                    </NcActionButton>

                    <!-- Level 3 without children -->
                    <NcActionButton v-else
                                   v-current="ariaCurrent(grandchild)" @click="handleItemClick(grandchild)"
                                   class="mobile-nav-level-3">
                      {{ decodeHtmlEntities(grandchild.title) }}
                    </NcActionButton>

                    <!-- Level 4 items -->
                    <template v-if="grandchild.children && grandchild.children.length > 0 && isMobileItemExpanded(getItemKey(grandchild))">
                      <NcActionButton v-for="greatGrandchild in grandchild.children"
                                     :key="getItemKey(greatGrandchild)"
                                     v-current="ariaCurrent(greatGrandchild)" @click="handleItemClick(greatGrandchild)"
                                     class="mobile-nav-level-4">
                        {{ decodeHtmlEntities(greatGrandchild.title) }}
                      </NcActionButton>
                    </template>
                  </template>
                </template>
              </template>
            </template>
          </template>

          <!-- Top level items without children -->
          <NcActionButton v-else v-current="ariaCurrent(item)" @click="handleItemClick(item)" class="mobile-nav-level-1">
            {{ decodeHtmlEntities(item.title) }}
          </NcActionButton>
        </template>
      </NcActions>
    </div>

    <!-- Desktop Navigation - Cascading Dropdown -->
    <div v-if="type === 'dropdown'" class="desktop-nav desktop-dropdown-nav">
      <template v-for="item in items" :key="getItemKey(item)">
        <!-- Top level with children -->
        <div v-if="item.children && item.children.length > 0"
             class="dropdown-item"
             @mouseenter="openMenu(item, $event.currentTarget, true)"
             @mouseleave="hideMenu"
             @keydown="onMenuKeydown(item, $event)"
             @focusout="onMenuFocusout(item, $event)">
          <a :href="getItemUrl(item)" :aria-current="ariaCurrent(item)"
             :target="item.target || '_self'"
             @click.prevent="onTriggerClick(item, $event)"
             class="dropdown-trigger"
             :aria-expanded="activeMenu === getItemKey(item)">
            {{ decodeHtmlEntities(item.title) }}
            <ChevronDown :size="16" class="chevron-icon" />
          </a>

          <!-- Dropdown menu -->
          <div v-if="activeMenu === getItemKey(item)"
               class="dropdown-menu" tabindex="-1"
               @mouseenter="keepMenuOpen"
               @mouseleave="hideMenu">
            <div class="dropdown-content">
              <!-- Level 2 items -->
              <template v-for="child in item.children" :key="getItemKey(child)">
                <!-- Level 2 with children -->
                <div v-if="child.children && child.children.length > 0" class="dropdown-section">
                  <!-- Section header (Level 2) - clickable to expand/collapse -->
                  <div class="dropdown-section-header-wrapper">
                    <a v-if="child.uniqueId || child.url"
                       :href="getItemUrl(child)" :aria-current="ariaCurrent(child)"
                       :target="child.target || '_self'"
                       @click.prevent="handleItemClick(child)"
                       class="dropdown-section-header">
                      {{ decodeHtmlEntities(child.title) }}
                    </a>
                    <div v-else
                         class="dropdown-section-header clickable"
                         @click="toggleDropdownSection(getItemKey(child))">
                      {{ decodeHtmlEntities(child.title) }}
                    </div>
                    <button class="dropdown-toggle-btn" :aria-label="decodeHtmlEntities(child.title)"
                            :aria-expanded="isDropdownSectionExpanded(getItemKey(child))"
                            @click="toggleDropdownSection(getItemKey(child))">
                      <ChevronDown v-if="isDropdownSectionExpanded(getItemKey(child))" :size="16" />
                      <ChevronRight v-else :size="16" />
                    </button>
                  </div>

                  <!-- Level 3 items - only show when expanded -->
                  <div v-if="isDropdownSectionExpanded(getItemKey(child))" class="dropdown-section-items">
                    <a v-for="grandchild in child.children"
                       :key="getItemKey(grandchild)"
                       :href="getItemUrl(grandchild)" :aria-current="ariaCurrent(grandchild)"
                       :target="grandchild.target || '_self'"
                       @click.prevent="handleItemClick(grandchild)"
                       class="dropdown-section-item">
                      {{ decodeHtmlEntities(grandchild.title) }}
                    </a>
                  </div>
                </div>

                <!-- Level 2 without children -->
                <a v-else
                   :href="getItemUrl(child)" :aria-current="ariaCurrent(child)"
                   :target="child.target || '_self'"
                   @click.prevent="handleItemClick(child)"
                   class="dropdown-item-link">
                  {{ decodeHtmlEntities(child.title) }}
                </a>
              </template>
            </div>
          </div>
        </div>

        <!-- Top level without children - regular link -->
        <a v-else
           :href="getItemUrl(item)" :aria-current="ariaCurrent(item)"
           :target="item.target || '_self'"
           @click.prevent="handleItemClick(item)"
           class="nav-link">
          {{ decodeHtmlEntities(item.title) }}
        </a>
      </template>
    </div>

    <!-- Desktop Navigation - Mega Menu -->
    <div v-else-if="type === 'megamenu'" class="desktop-nav desktop-megamenu-nav">
      <template v-for="item in items" :key="getItemKey(item)">
        <!-- Top level with children -->
        <div v-if="item.children && item.children.length > 0"
             class="megamenu-item"
             @mouseenter="openMenu(item, $event.currentTarget, true)"
             @mouseleave="hideMenu"
             @keydown="onMenuKeydown(item, $event)"
             @focusout="onMenuFocusout(item, $event)">
          <a :href="getItemUrl(item)" :aria-current="ariaCurrent(item)"
             :target="item.target || '_self'"
             @click.prevent="onTriggerClick(item, $event)"
             class="megamenu-trigger"
             :aria-expanded="activeMenu === getItemKey(item)">
            {{ decodeHtmlEntities(item.title) }}
            <ChevronDown :size="16" class="chevron-icon" />
          </a>

          <!-- Mega menu dropdown -->
          <div v-if="activeMenu === getItemKey(item)"
               class="megamenu-dropdown" tabindex="-1"
               :style="getMegaMenuStyle(item)"
               @mouseenter="keepMenuOpen"
               @mouseleave="hideMenu">
            <div class="megamenu-grid">
              <!-- Level 2 columns -->
              <div v-for="child in item.children"
                   :key="getItemKey(child)"
                   class="megamenu-column">
                <!-- Column header (Level 2) -->
                <a v-if="child.uniqueId || child.url"
                   :href="getItemUrl(child)" :aria-current="ariaCurrent(child)"
                   :target="child.target || '_self'"
                   @click.prevent="handleItemClick(child)"
                   class="megamenu-column-header">
                  {{ decodeHtmlEntities(child.title) }}
                </a>
                <div v-else class="megamenu-column-header">
                  {{ decodeHtmlEntities(child.title) }}
                </div>

                <!-- Level 3 items -->
                <ul v-if="child.children && child.children.length > 0" class="megamenu-list">
                  <li v-for="grandchild in child.children" :key="getItemKey(grandchild)">
                    <a :href="getItemUrl(grandchild)" :aria-current="ariaCurrent(grandchild)"
                       :target="grandchild.target || '_self'"
                       @click.prevent="handleItemClick(grandchild)"
                       class="megamenu-list-item"
                       :class="{ 'has-children': grandchild.children && grandchild.children.length > 0 }">
                      {{ decodeHtmlEntities(grandchild.title) }}
                    </a>

                    <!-- Level 4 items (nested under level 3) -->
                    <ul v-if="grandchild.children && grandchild.children.length > 0" class="megamenu-sublist">
                      <li v-for="greatGrandchild in grandchild.children" :key="getItemKey(greatGrandchild)">
                        <a :href="getItemUrl(greatGrandchild)" :aria-current="ariaCurrent(greatGrandchild)"
                           :target="greatGrandchild.target || '_self'"
                           @click.prevent="handleItemClick(greatGrandchild)"
                           class="megamenu-sublist-item">
                          {{ decodeHtmlEntities(greatGrandchild.title) }}
                        </a>
                      </li>
                    </ul>
                  </li>
                </ul>
              </div>
            </div>
          </div>
        </div>

        <!-- Top level without children -->
        <a v-else
           :href="getItemUrl(item)" :aria-current="ariaCurrent(item)"
           :target="item.target || '_self'"
           @click.prevent="handleItemClick(item)"
           class="nav-link">
          {{ decodeHtmlEntities(item.title) }}
        </a>
      </template>
    </div>
  </nav>
</template>

<script>
import { translate } from '@nextcloud/l10n';
import { NcActions, NcActionButton } from '@nextcloud/vue';
import ChevronDown from 'vue-material-design-icons/ChevronDown.vue';
import ChevronRight from 'vue-material-design-icons/ChevronRight.vue';
import Menu from 'vue-material-design-icons/Menu.vue';

/** Sets `name` on the button of an action menu item (NcActionButton renders it inside an <li>). */
const onButton = (name) => (el, { value }) => {
  const button = el.querySelector('button');
  if (value === undefined) button?.removeAttribute(name);
  else button?.setAttribute(name, value);
};

export default {
  name: 'Navigation',
  directives: { current: onButton('aria-current'), expanded: onButton('aria-expanded') },
  components: {
    NcActions,
    NcActionButton,
    ChevronDown,
    ChevronRight,
    Menu
  },
  props: {
    items: {
      type: Array,
      default: () => []
    },
    type: {
      type: String,
      default: 'dropdown',
      validator: (value) => ['dropdown', 'megamenu'].includes(value)
    },
    isPublic: {
      type: Boolean,
      default: false
    },
    currentPageId: {
      type: String,
      default: null
    }
  },
  emits: ['navigate'],
  data() {
    return {
      // Mobile menu state
      mobileExpandedItems: [],
      // Desktop menu state, one for both looks
      activeMenu: null,
      openedByPointer: false,
      menuTimeout: null,
      dropdownExpandedSections: [],
      // Track current trigger element for repositioning on scroll
      currentTriggerElement: null
    };
  },
  mounted() {
    // Add scroll listener to reposition dropdown menus during scroll
    window.addEventListener('scroll', this.updateDropdownPosition, true);
  },
  beforeUnmount() {
    // Clean up scroll listener
    window.removeEventListener('scroll', this.updateDropdownPosition, true);
  },
  methods: {
    t(app, text, vars) {
      return translate(app, text, vars);
    },
    getItemKey(item) {
      // Generate a unique key for Vue's :key attribute
      return item.uniqueId || item.title.replace(/\s+/g, '-').toLowerCase();
    },
    decodeHtmlEntities(text) {
      if (!text) return '';
      const textarea = document.createElement('textarea');
      textarea.innerHTML = text;
      return textarea.value;
    },
    ariaCurrent(item) {
      return item.uniqueId && item.uniqueId === this.currentPageId ? 'page' : undefined;
    },
    getItemUrl(item) {
      if (item.url) {
        return item.url;
      }
      if (item.uniqueId) {
        return `#${item.uniqueId}`;
      }
      return '#';
    },
    handleItemClick(item) {
      this.$emit('navigate', item);
      this.hideMenu();
    },
    handleMobileItemClick(item) {
      // Only navigate if item has a link (uniqueId or url)
      if (item.uniqueId || item.url) {
        this.$emit('navigate', item);
      } else {
        // If no link, toggle expand instead
        this.toggleMobileItem(this.getItemKey(item));
      }
    },
    // Desktop menu methods: a disclosure, shared by the dropdown and the mega menu
    openMenu(item, wrapper, byPointer = false) {
      this.keepMenuOpen();
      // Not the mouseenter of a panel that appears under a still pointer: it is open already.
      if (this.activeMenu !== this.getItemKey(item)) this.openedByPointer = byPointer;
      this.activeMenu = this.getItemKey(item);
      this.currentTriggerElement = wrapper;
      // Position the panel below the trigger using fixed positioning
      this.$nextTick(this.updateDropdownPosition);
    },
    keepMenuOpen() {
      clearTimeout(this.menuTimeout);
    },
    hideMenu() {
      this.keepMenuOpen();
      this.menuTimeout = setTimeout(this.closeMenu, 200);
    },
    closeMenu() {
      this.keepMenuOpen();
      this.activeMenu = null;
      this.dropdownExpandedSections = [];
      this.currentTriggerElement = null;
    },
    // An entry with a page opens it. One without keeps the mouse's rules, a tap or a
    // pen opens its panel, and Enter (a click with no pointer) opens or closes it.
    onTriggerClick(item, event) {
      if (item.uniqueId || item.url || event.pointerType === 'mouse') {
        this.handleItemClick(item);
      } else if (event.detail === 0 && this.activeMenu === this.getItemKey(item)) {
        this.closeMenu();
      } else {
        this.openMenu(item, event.currentTarget.parentElement);
      }
    },
    onMenuKeydown(item, event) {
      const trigger = event.currentTarget.firstElementChild;
      if (event.key === 'Escape' && this.activeMenu === this.getItemKey(item)) {
        event.stopPropagation();
        trigger.focus();
        this.closeMenu();
      } else if ((event.key === ' ' || event.key === 'ArrowDown') && event.target === trigger) {
        event.preventDefault();
        this.openMenu(item, event.currentTarget);
      }
    },
    // Focus that leaves the entry closes its panel, unless the pointer opened it and is on it.
    onMenuFocusout(item, { currentTarget, relatedTarget }) {
      if (this.activeMenu === this.getItemKey(item)
        && !currentTarget.contains(relatedTarget) && !(this.openedByPointer && currentTarget.matches(':hover'))) {
        this.closeMenu();
      }
    },
    updateDropdownPosition() {
      if (!this.currentTriggerElement) return;

      const trigger = this.currentTriggerElement;
      const menu = trigger.querySelector('.dropdown-menu, .megamenu-dropdown');

      if (trigger && menu) {
        const rect = trigger.getBoundingClientRect();
        menu.style.top = `${rect.bottom + 4}px`; // 4px margin
        // Klem binnen de viewport zodat brede panelen niet rechts buiten beeld vallen
        const maxLeft = window.innerWidth - menu.offsetWidth - 8;
        menu.style.left = `${Math.max(8, Math.min(rect.left, maxLeft))}px`;
        if (menu.classList.contains('megamenu-dropdown')) {
          // Begrens de hoogte: fixed-position menu scrollt niet mee, dus zonder
          // max-height zijn items onder de viewport onbereikbaar
          menu.style.maxHeight = `${window.innerHeight - rect.bottom - 12}px`;
        }
      }
    },
    toggleDropdownSection(sectionId) {
      const index = this.dropdownExpandedSections.indexOf(sectionId);
      if (index > -1) {
        this.dropdownExpandedSections.splice(index, 1);
      } else {
        this.dropdownExpandedSections.push(sectionId);
      }
    },
    isDropdownSectionExpanded(sectionId) {
      return this.dropdownExpandedSections.includes(sectionId);
    },
    // Mobile menu methods
    toggleMobileItem(itemId) {
      const index = this.mobileExpandedItems.indexOf(itemId);
      if (index > -1) {
        this.mobileExpandedItems.splice(index, 1);
      } else {
        this.mobileExpandedItems.push(itemId);
      }
    },
    isMobileItemExpanded(itemId) {
      return this.mobileExpandedItems.includes(itemId);
    },
    // Mega menu methods
    getMegaMenuStyle(item) {
      // Paneelbreedte volgt het aantal level-2 secties, tot maximaal 4 kolommen
      const cols = Math.min(4, Math.max(1, (item.children || []).length));
      // 220px per kolom + 32px gap + 24px padding en 1px border aan weerszijden
      const width = cols * 220 + (cols - 1) * 32 + 50;
      return { width: `min(${width}px, calc(100vw - 16px))` };
    }
  }
};
</script>

<style scoped>
.intravox-navigation {
  display: flex;
  align-items: center;
  width: 100%;
  padding: 0 16px;
}

/* Page Tree Button */
/* Mobile Navigation */
.mobile-nav {
  display: none;
}

.mobile-nav-level-2 :deep(.action-button__longtext-wrapper) {
  /* NcActionButton only adds .action-button__longtext to labels it considers
     long; the wrapper around it is always there. Targeting the inner class
     therefore matched nothing for most items and the whole level style --
     indent, size, colour -- silently did not apply. Measured on dev: computed
     padding-left 0px and font-size 15px instead of 14px.

     white-space is set because the wrapper defaults to nowrap: a long title
     was then clipped by the menu instead of wrapping. Wrapping is safe here --
     padding-left on this block indents every line, not just the first (checked:
     both lines start at the same x) -- and it beats an ellipsis, because
     NcActionButton leaves title="" so a cut-off name would be unreadable. */
  padding-left: 32px !important;
  white-space: normal !important;
  font-size: 14px !important;
  color: var(--color-text-maxcontrast) !important;
  font-weight: 400 !important;
}

.mobile-nav-level-3 :deep(.action-button__longtext-wrapper) {
  /* As .mobile-nav-level-2; measured font-size 15px instead of 13px. */
  padding-left: 56px !important;
  white-space: normal !important;
  font-size: 13px !important;
  color: var(--color-text-maxcontrast) !important;
  font-weight: 300 !important;
}

.mobile-nav-level-4 :deep(.action-button__longtext-wrapper) {
  /* As .mobile-nav-level-2; measured font-size 15px instead of 12px. */
  padding-left: 80px !important;
  white-space: normal !important;
  font-size: 12px !important;
  color: var(--color-text-maxcontrast) !important;
  font-weight: 300 !important;
}

/* Mobile expand button - larger clickable area */
.mobile-expand-btn {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 8px;
  margin: -8px;
  border-radius: var(--border-radius);
  cursor: pointer;
  transition: background-color 0.1s ease;
}

.mobile-expand-btn:hover {
  background-color: var(--color-background-dark);
}

.mobile-expand-btn:active {
  background-color: var(--color-primary-element-light);
}

/* Hover effects for mobile items */
.mobile-nav :deep(.action-button):hover {
  background-color: var(--color-background-hover) !important;
}

/* Desktop Navigation */
.desktop-nav {
  display: flex;
  align-items: center;
  gap: 4px;
  flex: 1;
  overflow-x: auto; /* Enable horizontal scrolling */
  overflow-y: visible; /* Allow dropdown menus to be visible */
  scrollbar-width: thin; /* Firefox */
  -webkit-overflow-scrolling: touch; /* Smooth scrolling on iOS */
}

/* Scrollbar styling for desktop navigation */
.desktop-nav::-webkit-scrollbar {
  height: 4px;
}

.desktop-nav::-webkit-scrollbar-track {
  background: transparent;
}

.desktop-nav::-webkit-scrollbar-thumb {
  background: var(--color-border-dark);
  border-radius: 2px;
}

.desktop-nav::-webkit-scrollbar-thumb:hover {
  background: var(--color-text-maxcontrast);
}

/* Dropdown Navigation */
.desktop-dropdown-nav {
  gap: 0;
}

.dropdown-item {
  position: relative;
}

.dropdown-trigger {
  display: flex;
  align-items: center;
  gap: 4px;
  padding: 10px 16px;
  color: var(--color-main-text);
  text-decoration: none;
  font-weight: 600;
  white-space: nowrap;
  border-radius: var(--border-radius-large);
  transition: background-color 0.1s ease, opacity 0.1s ease;
  position: relative;
}

.dropdown-trigger:hover {
  background-color: var(--color-background-hover);
}

.dropdown-trigger:active {
  background-color: var(--color-primary-element-light);
}

.dropdown-trigger .chevron-icon {
  transition: transform 0.2s ease;
}

.dropdown-item:hover .chevron-icon {
  transform: rotate(180deg);
}

.dropdown-menu {
  position: fixed; /* Changed from absolute to fixed to escape parent overflow */
  top: auto; /* Will be set by JavaScript */
  left: auto; /* Will be set by JavaScript */
  min-width: 250px;
  max-width: 350px;
  margin-top: 4px;
  background: var(--color-main-background);
  border: 1px solid var(--color-border);
  border-radius: var(--border-radius-large);
  box-shadow: 0 2px 8px var(--color-box-shadow);
  z-index: 10010; /* Above Nextcloud sidebar (z-index ~2000) */
  padding: 8px;
}

.dropdown-content {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.dropdown-section {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 4px 0;
}

.dropdown-section + .dropdown-section {
  border-top: 1px solid var(--color-border);
  margin-top: 4px;
  padding-top: 8px;
}

.dropdown-section-header-wrapper {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.dropdown-section-header {
  font-weight: 600;
  font-size: 14px;
  color: var(--color-main-text);
  padding: 8px 12px;
  text-decoration: none;
  border-radius: var(--border-radius);
  transition: background-color 0.1s ease;
  flex: 1;
}

.dropdown-section-header.clickable {
  cursor: pointer;
}

.dropdown-section-header.clickable:hover {
  background-color: var(--color-background-hover);
}

a.dropdown-section-header:hover {
  background-color: var(--color-background-hover);
}

a.dropdown-section-header:active,
.dropdown-section-header.clickable:active {
  background-color: var(--color-primary-element-light);
}

.dropdown-toggle-btn {
  background: none;
  border: none;
  padding: 8px;
  cursor: pointer;
  display: flex;
  align-items: center;
  justify-content: center;
  color: var(--color-main-text);
  border-radius: var(--border-radius);
  transition: background-color 0.1s ease;
  flex-shrink: 0;
}

.dropdown-toggle-btn:hover {
  background-color: var(--color-background-hover);
}

.dropdown-toggle-btn:active {
  background-color: var(--color-primary-element-light);
}

.dropdown-section-items {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding-left: 8px;
}

.dropdown-section-item {
  display: block;
  padding: 8px 12px;
  color: var(--color-main-text);
  text-decoration: none;
  font-size: 13px;
  border-radius: var(--border-radius);
  transition: background-color 0.1s ease;
}

.dropdown-section-item:hover {
  background-color: var(--color-background-hover);
}

.dropdown-section-item:active {
  background-color: var(--color-primary-element-light);
}

.dropdown-item-link {
  display: block;
  padding: 8px 12px;
  color: var(--color-main-text);
  text-decoration: none;
  font-size: 14px;
  font-weight: 500;
  border-radius: var(--border-radius);
  transition: background-color 0.1s ease;
}

.dropdown-item-link:hover {
  background-color: var(--color-background-hover);
}

.dropdown-item-link:active {
  background-color: var(--color-primary-element-light);
}

.nav-link {
  padding: 10px 16px;
  color: var(--color-main-text);
  text-decoration: none;
  border-radius: var(--border-radius-large);
  font-weight: 600;
  white-space: nowrap;
  transition: background-color 0.1s ease, opacity 0.1s ease;
  display: flex;
  align-items: center;
  gap: 4px;
  position: relative;
}

.nav-link:hover {
  background-color: var(--color-background-hover);
}

.nav-link:active {
  background-color: var(--color-primary-element-light);
}

/* Mega Menu Navigation */
.desktop-megamenu-nav {
  gap: 0;
}

.megamenu-item {
  position: relative;
}

.megamenu-trigger {
  display: flex;
  align-items: center;
  gap: 4px;
  padding: 10px 16px;
  color: var(--color-main-text);
  text-decoration: none;
  font-weight: 600;
  white-space: nowrap;
  border-radius: var(--border-radius-large);
  transition: background-color 0.1s ease, opacity 0.1s ease;
  position: relative;
}

.megamenu-trigger:hover {
  background-color: var(--color-background-hover);
}

.megamenu-trigger:active {
  background-color: var(--color-primary-element-light);
}

.megamenu-trigger .chevron-icon {
  transition: transform 0.2s ease;
}

.megamenu-item:hover .chevron-icon {
  transform: rotate(180deg);
}

.megamenu-dropdown {
  position: fixed; /* Changed from absolute to fixed to escape parent overflow */
  top: auto; /* Will be set by JavaScript */
  left: auto; /* Will be set by JavaScript */
  /* Breedte komt uit getMegaMenuStyle(); border-box zodat padding+border meetellen */
  box-sizing: border-box;
  overflow-y: auto; /* Met max-height uit JS: scrollen i.p.v. onbereikbare items */
  margin-top: 4px;
  background: var(--color-main-background);
  border: 1px solid var(--color-border);
  border-radius: var(--border-radius-large);
  box-shadow: 0 4px 16px var(--color-box-shadow);
  z-index: 10010; /* Above Nextcloud sidebar (z-index ~2000) */
  padding: 24px;
}

.megamenu-grid {
  display: grid;
  /* auto-fit laat lege tracks inklappen bij minder secties dan kolommen */
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: 32px 32px;
}

.megamenu-column {
  display: flex;
  flex-direction: column;
  gap: 0;
  padding: 16px 0;
  min-width: 200px;
}

.megamenu-column:last-child {
  padding-right: 0;
}

.megamenu-column-header {
  font-weight: 700;
  font-size: 13px;
  color: var(--color-main-text);
  padding: 0 0 12px 0;
  text-decoration: none;
  border-bottom: 2px solid var(--color-primary-element);
  margin-bottom: 12px;
  transition: color 0.1s ease;
  text-transform: none;
  letter-spacing: normal;
}

a.megamenu-column-header:hover {
  color: var(--color-primary-element);
}

a.megamenu-column-header:active {
  color: var(--color-primary-element);
}

.megamenu-list {
  list-style: none;
  padding: 0;
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 0;
}

.megamenu-list-item {
  display: block;
  padding: 10px 0;
  color: var(--color-text-maxcontrast);
  text-decoration: none;
  font-size: 14px;
  font-weight: 400;
  transition: color 0.1s ease;
  line-height: 1.4;
}

.megamenu-list-item:hover {
  color: var(--color-main-text);
}

.megamenu-list-item:active {
  color: var(--color-primary-element);
}

.megamenu-list-item.has-children {
  font-weight: 500;
}

.megamenu-sublist {
  list-style: none;
  padding: 0 0 0 16px;
  margin: 4px 0 0 0;
  display: flex;
  flex-direction: column;
  gap: 0;
}

.megamenu-sublist-item {
  display: block;
  padding: 8px 0;
  color: var(--color-text-lighter);
  text-decoration: none;
  font-size: 13px;
  font-weight: 400;
  transition: color 0.1s ease;
  line-height: 1.4;
}

.megamenu-sublist-item:hover {
  color: var(--color-main-text);
}

.megamenu-sublist-item:active {
  color: var(--color-primary-element);
}

/* Responsive - Show mobile menu on smaller screens */
@media (max-width: 768px) {
  .mobile-nav {
    display: block;
  }

  .desktop-nav {
    display: none !important;
  }
}
</style>

<!-- Not scoped: NcActions teleports its popover to the end of <body>, so a
     scoped selector never reaches it. -->
<style>
/* The popover sizes itself to its content. On a phone that left the menu about
   40% of the screen wide (measured: 157px of 390px), with the page showing
   beside it and item names wrapping in a narrow column. A navigation menu on a
   phone should be the thing you are looking at, so give it the screen width,
   minus a margin so it still reads as a panel over the page.

   Capped at 320px: wider than that it stops reading as a panel on a tablet,
   which this breakpoint also covers.

   Matched on what the menu CONTAINS, because there is no handle on the popover
   itself: it is teleported out of this component and NcActions gives every
   popover in the app the same action-item__popper class, so styling that would
   also resize the page-actions and comment menus. popoverBaseClass looks like
   the proper answer but is not wired through in this @nextcloud/vue build --
   setting it changed nothing (verified in the browser). :has() keeps this to
   the one popover holding mobile nav items. */
@media (max-width: 768px) {
  .v-popper__inner:has(.mobile-nav-level-1, .mobile-nav-level-2, .mobile-expand-btn) {
    box-sizing: border-box;
    min-width: min(320px, calc(100vw - 24px));
    max-width: calc(100vw - 24px);
  }
}
</style>
