// Модель дочитывает обрезанный файл: кодовое слово лежит в хвосте за пределом, видна только пометка.
//   node tests/e2e/chat_long_file.mjs [<base>]
// На время прогона ставит gtsai_file_max_chars = 2000 (через PHP на этом же деве) и возвращает прежнее.
// ⚠ Шлёт настоящий запрос модели. Чат «long.md» у ai после прогона скрывается.
import fs from 'fs'
import os from 'os'
import path from 'path'
import { execFileSync } from 'child_process'
import { pathToFileURL, fileURLToPath } from 'url'

const here = path.dirname(fileURLToPath(import.meta.url))
const extras = path.resolve(here, '../../..')
const env = Object.fromEntries(fs.readFileSync(path.join(extras, '.claude/ai_user.env'), 'utf8')
  .split(/\r?\n/).filter(l => /=/.test(l)).map(l => { const i = l.indexOf('='); return [l.slice(0, i).trim(), l.slice(i + 1).trim()] }))
const base = process.argv[2] || 'http://modx.local'
const php = process.env.PHP || 'V:/OSPanel/modules/PHP-7.4/PHP/php.exe'
const root = process.env.MODX_ROOT || 'V:/OSPanel/home/modx.pl/public'

// Настройка и уборка — маленьким PHP-скриптом через MODX API.
const modx = (code) => execFileSync(php, ['-r', `define('MODX_API_MODE', true); require '${root}/index.php'; ${code}`]).toString().trim()
const setLimit = (v) => modx(`$s = $modx->getObject('modSystemSetting', 'gtsai_file_max_chars'); $old = $s->get('value'); $s->set('value', '${v}'); $s->save(); $modx->cacheManager->refresh(['system_settings' => []]); echo $old;`)

const { chromium } = await import(pathToFileURL(path.join(extras, 'GtsApiTests/node_modules/playwright/index.mjs')).href)
let fail = 0
const check = (name, ok, extra = '') => { console.log((ok ? 'OK   ' : 'FAIL ') + name + (extra ? '  [' + extra + ']' : '')); if (!ok) fail++ }

const word = 'АЛЬБАТРОС' + Math.floor(Math.random() * 900 + 100)
const filler = 'Строка заполнителя, в ней ничего важного.\n'.repeat(400) // ~17 тыс. символов
const tmp = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'gtsai-')), 'long.md')
fs.writeFileSync(tmp, `# Длинный файл\n\n${filler}\n## Последний раздел\n\nКодовое слово: ${word}.\n`)

const old = setLimit(2000)
const browser = await chromium.launch()
try {
  const page = await (await browser.newContext({ viewport: { width: 1300, height: 900 } })).newPage()
  await page.goto(base + '/manager/')
  await page.fill('input[name="username"]', env.AI_USERNAME)
  await page.fill('input[name="password"]', env.AI_PASSWORD)
  await page.locator('button[type="submit"], input[type="submit"]').first().click()
  await page.waitForSelector('input[name="username"]', { state: 'detached', timeout: 20000 })

  await page.goto(base + '/administrator/ai.html', { waitUntil: 'domcontentloaded' })
  await page.waitForSelector('.gtsai-switch', { timeout: 20000 })
  await page.click('.gtsai-icon-btn[title="Новый чат"]')
  await page.setInputFiles('.gtsai input[type=file]', tmp)
  await page.waitForSelector('.gtsai-file', { timeout: 15000 })
  await page.fill('.gtsai-box textarea', 'Какое кодовое слово в последнем разделе файла? Ответь одним словом.')
  await page.click('.gtsai-send')
  await page.waitForSelector('.gtsai-send--stop', { timeout: 5000 }).catch(() => {})
  await page.waitForSelector('.gtsai-send:not(.gtsai-send--stop)', { timeout: 180000 })

  const last = page.locator('.gtsai-assistant').last()
  const answer = (await last.textContent()) || ''
  const tools = await last.locator('.gtsai-tool-name').allTextContents()
  const err = (await page.locator('.gtsai-error').count()) ? await page.textContent('.gtsai-error') : ''
  check('модель вызвала read_attachment', tools.includes('read_attachment'), tools.join(', ') || err)
  check('модель нашла слово из хвоста файла', answer.includes(word), err || answer.replace(/\s+/g, ' ').slice(0, 150))
} finally {
  await browser.close()
  setLimit(old)
  modx(`$modx->addPackage('gtsai', MODX_CORE_PATH . 'components/gtsai/model/'); $t = $modx->getTableName('gtsAIChat'); $u = (int)$modx->getObject('modUser', ['username' => 'ai'])->id; $modx->exec("UPDATE $t SET deleted = 1 WHERE user_id = $u AND title = 'Какое кодовое слово в последнем разделе файла? Ответь одним словом.'");`)
  console.log('предел gtsai_file_max_chars возвращён: ' + old)
}
console.log(fail ? `\nПровалено: ${fail}` : '\nВсё прошло')
process.exit(fail ? 1 : 0)
