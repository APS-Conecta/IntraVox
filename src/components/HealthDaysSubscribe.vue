<!--
  SPDX-FileCopyrightText: 2026 APS Conecta
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<!-- Only the block that reads the link the site command keeps, and that link alone, offers it
	     (IntraVox#229). Calendario takes no address from a link: the person pastes it there. -->
	<div v-if="offered" class="health-days-subscribe">
		<NcButton @click="copyLink">
			<template #icon>
				<CalendarPlus :size="20" />
			</template>
			{{ t('intravox', 'Add to my calendar') }}
		</NcButton>
		<!-- TRANSLATORS: The names between quotes are the ones the Calendar app shows -->
		<NcTextField
			v-if="opened"
			ref="link"
			:model-value="link"
			readonly
			:label="t('intravox', 'Calendar link')"
			:helper-text="t('intravox', 'In Calendar, beside «My calendars», choose + («Add new»), then «New subscription from link (read-only)», and paste the link.')" />
	</div>
</template>

<script>
import { showError, showSuccess } from '@nextcloud/dialogs';
import { loadState } from '@nextcloud/initial-state';
import { translate as t } from '@nextcloud/l10n';
import { NcButton, NcTextField } from '@nextcloud/vue';
import CalendarPlus from 'vue-material-design-icons/CalendarPlus.vue';

export default {
	name: 'HealthDaysSubscribe',
	components: { CalendarPlus, NcButton, NcTextField },
	props: {
		widget: {
			type: Object,
			required: true,
		},
	},
	data() {
		return { link: loadState('intravox', 'healthDays', ''), opened: false };
	},
	computed: {
		offered() {
			const { calendarIds = [], externalIcsUrls = [] } = this.widget;
			return calendarIds.length === 0 && externalIcsUrls.length === 1 && externalIcsUrls[0] === this.link;
		},
	},
	methods: {
		t,
		async copyLink() {
			this.opened = true;
			try {
				await navigator.clipboard.writeText(this.link);
				showSuccess(t('intravox', 'Link copied to clipboard'));
			} catch {
				showError(t('intravox', 'Could not copy automatically. Please copy the selected URL.'));
			}
			await this.$nextTick();
			// The field's label and its sentence are read out with the focus.
			this.$refs.link?.focus();
			this.$refs.link?.select();
		},
	},
};
</script>

<style scoped>
.health-days-subscribe {
	display: flex;
	flex-direction: column;
	gap: 8px;
	margin-top: 8px;
	padding: 8px;
	/* Its own background: the block's may be the theme's primary colour. */
	background: var(--color-main-background);
	border-radius: var(--border-radius-large);
}
</style>
