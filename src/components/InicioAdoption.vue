<!--
  - SPDX-FileCopyrightText: 2026 APS Conecta
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcNoteCard v-if="!adopted" type="info">
		<p>{{ t('intravox', 'A newer «Inicio» is available. The current one stays in the page\'s versions.') }}</p>
		<NcButton type="primary" :disabled="adopting" @click="adopt">
			{{ t('intravox', 'Adopt the new «Inicio»') }}
		</NcButton>
	</NcNoteCard>
</template>

<script>
import { NcButton, NcNoteCard } from '@nextcloud/vue'
import { showError, showSuccess } from '@nextcloud/dialogs'
import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'
import { translate as t } from '@nextcloud/l10n'

/** «Adoptar el nuevo Inicio», shown while a newer «Inicio» waits (spec IntraVox#34 «The site command»). */
export default {
	name: 'InicioAdoption',
	components: { NcButton, NcNoteCard },
	data() {
		return { adopting: false, adopted: false }
	},
	methods: {
		t,
		async adopt() {
			this.adopting = true
			try {
				await axios.post(generateUrl('/apps/intravox/api/settings/inicio'))
				this.adopted = true
				showSuccess(t('intravox', '«Inicio» was replaced'))
			} catch (error) {
				showError(t('intravox', 'The new «Inicio» could not be adopted'))
			} finally {
				this.adopting = false
			}
		},
	},
}
</script>
