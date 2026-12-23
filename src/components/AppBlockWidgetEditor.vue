<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
  <div class="app-block-widget-editor">
    <NcNoteCard v-if="failed" type="error">{{ t('intravox', 'The list of widgets could not be loaded.') }}</NcNoteCard>

    <NcSelect
      v-model="selected"
      :input-label="t('intravox', 'Widget')"
      :options="widgets"
      :loading="loading"
      :clearable="false"
      label="title"
    />
    <NcTextField v-model="title" :label="t('intravox', 'Widget title (optional)')" />
    <NcTextField v-model="count" type="number" min="1" max="20" :label="t('intravox', 'Number of items')" />
  </div>
</template>

<script>
import { NcNoteCard, NcSelect, NcTextField } from '@nextcloud/vue';
import axios from '@nextcloud/axios';
import { generateUrl } from '@nextcloud/router';
import { translate as t } from '@nextcloud/l10n';

/** The settings of an app block: which dashboard widget, its title and how many items (spec IntraVox#34 «App block»). */
export default {
  name: 'AppBlockWidgetEditor',
  components: { NcNoteCard, NcSelect, NcTextField },
  props: {
    widget: {
      type: Object,
      required: true,
    },
  },
  emits: ['update'],
  data() {
    return { widgets: [], loading: true, failed: false };
  },
  computed: {
    selected: {
      get() {
        return this.widgets.find((option) => option.id === this.widget.widgetId) || null;
      },
      set(option) {
        this.$emit('update', { widgetId: option.id });
      },
    },
    title: {
      get() {
        return this.widget.title || '';
      },
      set(title) {
        this.$emit('update', { title });
      },
    },
    count: {
      get() {
        return String(this.widget.count ?? '');
      },
      set(value) {
        // An emptied field is left out, so the block reads its default of three.
        this.$emit('update', { count: value === '' ? undefined : Number(value) });
      },
    },
  },
  async mounted() {
    try {
      const response = await axios.get(generateUrl('/apps/intravox/api/app-block'));
      this.widgets = response.data.widgets;
    } catch (error) {
      console.error('IntraVox: could not load the widget list', error);
      this.failed = true;
    } finally {
      this.loading = false;
    }
  },
  methods: { t },
};
</script>

<style scoped>
.app-block-widget-editor {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.app-block-widget-editor :deep(.v-select) {
  width: 100%;
}
</style>
