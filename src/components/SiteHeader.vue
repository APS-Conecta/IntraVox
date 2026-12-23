<!--
  SPDX-FileCopyrightText: 2026 APS Conecta
  SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<!-- The site header (spec IntraVox#34, «Site header»): the banner landmark, holding the menu.
	     Until the site command has set it, the menu sits below the slot and there is no header. -->
	<header v-if="header" class="intravox-site-header" role="banner">
		<div class="site-identity">
			<p class="site-name">
				{{ header.name }}
			</p>
			<p class="site-line">
				{{ header.line }}
			</p>
		</div>
		<div class="intravox-nav-bar">
			<Navigation v-bind="$attrs" />
		</div>
	</header>
	<slot />
	<div v-if="!header" class="intravox-nav-bar">
		<Navigation v-bind="$attrs" />
	</div>
</template>

<script>
import { loadState } from '@nextcloud/initial-state';
import Navigation from './Navigation.vue';

export default {
	name: 'SiteHeader',
	components: { Navigation },
	inheritAttrs: false,
	data() {
		return { header: loadState('intravox', 'siteHeader', null) };
	},
};
</script>

<style scoped>
.intravox-site-header {
	background: var(--color-main-background);
	border-top: 4px solid var(--color-primary-element);
}

.site-identity {
	padding: 12px 20px 8px;
	color: var(--color-main-text);
}

.site-name {
	font-size: 20px;
	font-weight: bold;
}

.site-line {
	color: var(--color-text-maxcontrast);
}

.intravox-nav-bar {
	background: var(--color-main-background);
	border-bottom: 1px solid var(--color-border);
	min-height: 50px;
	display: flex;
	align-items: center;
	width: 100%;
	box-sizing: border-box;
	position: relative;
	overflow: visible;
}
</style>
