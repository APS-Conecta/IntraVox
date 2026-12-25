// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The page's edit mode, as the specs that change a page's blocks leave it.

import { expect } from '@playwright/test'

/** Leaving edit mode releases the page's lock, so the next test finds the page free. */
export async function leaveEditMode(page) {
	await page.getByRole('button', { name: 'Cancelar edición' }).press('Enter')
	await expect(page.getByRole('button', { name: 'Editar página', exact: true })).toBeEnabled()
}
