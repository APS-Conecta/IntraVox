<!--
  SPDX-FileCopyrightText: 2026 APS Conecta
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<!-- Only the block that reads the link the site command keeps, and that link alone, has the button (IntraVox#229). -->
	<div v-if="offered" class="health-days-subscribe">
		<!-- Not `disabled` while it waits: that would take the focus away. -->
		<NcButton :aria-disabled="adding" @click="add">
			<template #icon>
				<Spinner v-if="adding" in-button />
				<CalendarPlus v-else :size="20" />
			</template>
			{{ t('intravox', 'Add to my calendar') }}
		</NcButton>
	</div>
</template>

<script>
import axios from '@nextcloud/axios';
import { showError, showSuccess } from '@nextcloud/dialogs';
import { loadState } from '@nextcloud/initial-state';
import { translate as t } from '@nextcloud/l10n';
import { generateUrl } from '@nextcloud/router';
import { NcButton } from '@nextcloud/vue';
import CalendarPlus from 'vue-material-design-icons/CalendarPlus.vue';
import { Spinner } from '../aps/spinner.js';

export default {
	name: 'HealthDaysSubscribe',
	components: { CalendarPlus, NcButton, Spinner },
	props: {
		widget: {
			type: Object,
			required: true,
		},
	},
	data() {
		return { link: loadState('intravox', 'healthDays', ''), adding: false };
	},
	computed: {
		offered() {
			const { calendarIds = [], externalIcsUrls = [] } = this.widget;
			return calendarIds.length === 0 && externalIcsUrls.length === 1 && externalIcsUrls[0] === this.link;
		},
	},
	methods: {
		t,
		async add() {
			if (this.adding) return;
			this.adding = true;
			try {
				await axios.post(generateUrl('/apps/intravox/api/calendar/health-days'));
				showSuccess(t('intravox', 'The health days are in your Calendar.'));
			} catch {
				showError(t('intravox', 'They could not be added. Try again.'));
			} finally {
				this.adding = false;
			}
		},
	},
};
</script>

<style scoped>
.health-days-subscribe {
	margin-top: 8px;
	padding: 8px;
	/* Its own background: the block's may be the theme's primary colour. */
	background: var(--color-main-background);
	border-radius: var(--border-radius-large);
}
</style>
