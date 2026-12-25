// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
// Writes the lists of THIRD-PARTY-NOTICES.md below its marker; `--check` fails when they are stale. The
// way of APS-Conecta/territorio's tools/notices.sh: the bundles' source maps say what ships, not package.json.
// Run at the root after: composer install --no-dev, npm ci, npx webpack --devtool hidden-source-map.
const fs = require('fs')
const NOTICES = 'THIRD-PARTY-NOTICES.md'
const MARKER = '<!-- Generated from here down by scripts/third-party-notices.js: do not edit. -->\n'
const HOLDER = /^(?!.*(<year>|yyyy|Copyright License|Free Software Foundation))(.{0,30}Copyright [(\d©A-Z]|\(c\) \d).*$/gm
// What a published dist without a source map carries, read by hand: read it again when its version moves.
const UNMAPPED = { 'emoji-mart-vue-fast': '@babel/runtime', 'floating-vue': 'vue-resize', webdav: '@buttercup/fetch balanced-match base-64 brace-expansion byte-length charenc crypt fast-xml-parser hot-patcher is-buffer layerr md5 minimatch nested-property path-posix querystringify requires-port strnum url-join url-parse' }
const read = (file) => fs.readFileSync(file, 'utf8')
const sources = (map) => JSON.parse(read(map)).sources.map((source) => source.replace(/^webpack:\/\/[^/]*\/(\.\/)?|\?.*/g, ''))
const packageDir = (source) => source.startsWith('webpack/') ? 'node_modules/webpack' : source.match(/^.*node_modules\/(@[^/]+\/)?[^/]+|$/)[0]
const wording = (text) => text.replace(HOLDER, '').replace(/http:/g, 'https:').replace(/\s+/g, '')
const head = read(NOTICES).split(MARKER)[0]
const rows = new Set(JSON.parse(read('vendor/composer/installed.json')).packages.map((p) => `| \`${p.name}\` | ${p.version} | ${p.license} | \`vendor/\` | in \`vendor/${p.name}/\` | ${p.source.url} |`))
const texts = {}
function add(dir, place) {
	const { name, version, license, author } = JSON.parse(read(`${dir}/package.json`))
	const by = `by ${author?.name ?? author}`
	const file = fs.readdirSync(dir).find((entry) => /^(licen[sc]e|copying)(?!s$|.*\.vue$)/i.test(entry))
	rows.add(`| \`${name}\` | ${version} | ${license} | ${place} | ${file || `none †, ${by}`} | https://www.npmjs.com/package/${name}/v/${version} |`)
	const text = read(file ? `${dir}/${file}` : 'LICENSE').trim()
	texts[wording(text)] ??= { text, holders: new Set() }
	texts[wording(text)].holders.add(`- \`${name}\` ${version}: ${(text.match(HOLDER) || [by]).map((line) => line.replace(/^\W+(?=Copy)/, '').trim()).join('; ')}`)
	return { name, inside: `inside \`${name}\` ${version}` }
}
for (const source of fs.readdirSync('js').filter((file) => file.endsWith('.map')).flatMap((file) => sources(`js/${file}`)).filter(packageDir).sort()) {
	const { name, inside } = add(packageDir(source), '`js/`')
	for (const inlined of fs.existsSync(`${source}.map`) ? sources(`${source}.map`).map(packageDir).filter(Boolean) : UNMAPPED[name]?.split(' ') || []) {
		const dir = `node_modules/${inlined.split('node_modules/').pop()}`
		if (fs.existsSync(dir)) add(dir, inside)
		else if (!head.includes(`| \`${dir.slice(13)}\` |`)) throw new Error(`${dir}, ${inside}, is not installed: add its row by hand above the marker of ${NOTICES}`)
	}
}
delete texts[wording(read('LICENSE'))]
const lists = ['\n| Package | Version | Licence | Where | Licence file | Source |\n|---|---|---|---|---|---|', ...[...rows].sort(), '\n## Licence texts',
	...Object.values(texts).map(({ text, holders }) => `\n${[...holders].sort().join('\n')}\n\n~~~text\n${text.replace(/\r/g, '')}\n~~~`).sort()].join('\n') + '\n'
if (!process.argv.includes('--check')) fs.writeFileSync(NOTICES, head + MARKER + lists)
else if (read(NOTICES) !== head + MARKER + lists) throw new Error(`${NOTICES} is stale: run scripts/third-party-notices.js as its header says and commit the result`)
