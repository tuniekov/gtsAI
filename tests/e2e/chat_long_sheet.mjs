// Модель дочитывает приложенную таблицу Excel: нужная позиция за первыми 300 строками, в запрос не попала.
//   node tests/e2e/chat_long_sheet.mjs [<base>]
// Книгу (420 позиций со случайными количествами) собирает PHPExcel через PHP на этом же деве.
// ⚠ Шлёт настоящий запрос модели. Свой чат у ai после прогона скрывается.
import fs from 'fs'
import os from 'os'
import path from 'path'
import { execFileSync } from 'child_process'
import { pathToFileURL, fileURLToPath } from 'url'

const extras = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..')
const env = Object.fromEntries(fs.readFileSync(path.join(extras, '.claude/ai_user.env'), 'utf8')
  .split(/\r?\n/).filter(l => /=/.test(l)).map(l => { const i = l.indexOf('='); return [l.slice(0, i).trim(), l.slice(i + 1).trim()] }))
const base = process.argv[2] || 'http://modx.local'
const php = process.env.PHP || 'V:/OSPanel/modules/PHP-7.4/PHP/php.exe'
const root = process.env.MODX_ROOT || 'V:/OSPanel/home/modx.pl/public'
const modx = (code) => execFileSync(php, ['-r', `define('MODX_API_MODE', true); require '${root}/index.php'; ${code}`]).toString().trim()

const target = 387
const qty = Array.from({ length: 420 }, () => Math.floor(Math.random() * 9000 + 1000))
const tmp = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'gtsai-')), 'zayavka.xlsx')
modx(`require_once gtsAPI::phpExcelPath($modx) . 'PHPExcel.php'; $b = new PHPExcel(); $s = $b->getActiveSheet(); $s->setTitle('Позиции');
  $s->setCellValue('A1', 'Наименование'); $s->setCellValue('B1', 'Кол-во'); $q = json_decode('${JSON.stringify(qty)}', true);
  foreach ($q as $i => $v) { $s->setCellValue('A' . ($i + 2), 'Позиция ' . ($i + 1)); $s->setCellValue('B' . ($i + 2), $v); }
  PHPExcel_IOFactory::createWriter($b, 'Excel2007')->save('${tmp.replace(/\\/g, '/')}');`)

const question = `Какое количество у строки «Позиция ${target}»? Ответь одним числом.`
const { chromium } = await import(pathToFileURL(path.join(extras, 'GtsApiTests/node_modules/playwright/index.mjs')).href)
let fail = 0
const check = (name, ok, extra = '') => { console.log((ok ? 'OK   ' : 'FAIL ') + name + (extra ? '  [' + extra + ']' : '')); if (!ok) fail++ }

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
  await page.fill('.gtsai-box textarea', question)
  await page.click('.gtsai-send')
  await page.waitForSelector('.gtsai-send--stop', { timeout: 5000 }).catch(() => {})
  await page.waitForSelector('.gtsai-send:not(.gtsai-send--stop)', { timeout: 180000 })

  const last = page.locator('.gtsai-assistant').last()
  const answer = ((await last.locator('.gtsai-md').textContent()) || '').replace(/\s+/g, ' ')
  const tools = await last.locator('.gtsai-tool-name').allTextContents()
  const err = (await page.locator('.gtsai-error').count()) ? await page.textContent('.gtsai-error') : ''
  check('модель дочитывала лист (sheet_read / sheet_find)', tools.some(t => /^sheet_(read|find)$/.test(t)), tools.join(', ') || err)
  check(`количество позиции ${target} = ${qty[target - 1]}`, answer.includes(String(qty[target - 1])), err || answer.slice(0, 150))
} finally {
  await browser.close()
  modx(`$modx->addPackage('gtsai', MODX_CORE_PATH . 'components/gtsai/model/'); $t = $modx->getTableName('gtsAIChat'); $u = (int)$modx->getObject('modUser', ['username' => 'ai'])->id; $modx->exec("UPDATE $t SET deleted = 1 WHERE user_id = $u AND title = " . $modx->quote('${question}'));`)
}
console.log(fail ? `\nПровалено: ${fail}` : '\nВсё прошло')
process.exit(fail ? 1 : 0)
