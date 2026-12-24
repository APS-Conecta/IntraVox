<!--
  SPDX-FileCopyrightText: 2026 APS Conecta
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<!-- The app routes by the address's hash, so the click moves the focus and leaves the address alone. -->
	<a href="#intravox-main-content" class="skip-link" @click.prevent="skip">{{ t('intravox', 'Skip to main content') }}</a>
</template>

<script>
import { translate as t } from '@nextcloud/l10n';

export default {
	name: 'SkipLink',
	methods: {
		t,
		// The page title, or its input in edit mode; both come before the page's content.
		skip() {
			const title = this.$el.parentElement.querySelector('.page-title-input, h1, h2');
			if (!title) return;
			if (!title.matches('input')) title.setAttribute('tabindex', '-1');
			title.focus();
		},
	},
};
</script>
