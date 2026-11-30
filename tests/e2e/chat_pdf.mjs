// Большой PDF-проект в чате: загрузка кусками через виджет, карточка вместо файла, модель читает инструментами pdf_*.
//   node tests/e2e/chat_pdf.mjs <base> <проект.pdf> [<страница чата>]
// Проверяет: у вложения число страниц; ответ дан; модель звала pdf_find / pdf_pages (а не получила файл целиком);
// в ответе есть размеры воздуховодов из проекта. ⚠ Настоящий запрос к модели. Свой чат у ai скрывается.
// На сервере нужен poppler (docs/ustanovka-pdf.md). Playwright — из Extras/GtsApiTests, логин ai — Extras/.claude/ai_user.env.
import fs from 'fs'
import path from 'path'
import { execFileSync } from 'child_process'
import { pathToFileURL, fileURLToPath } from 'url'

const tools = process.env.EXTRAS_TOOLS || path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..')
const env = Object.fromEntries(fs.readFileSync(path.join(tools, '.claude/ai_user.env'), 'utf8')
  .split(/\r?\n/).filter(l => /=/.test(l)).map(l => { const i = l.indexOf('='); return [l.slice(0, i).trim(), l.slice(i + 1).trim()] }))
const base = process.argv[2] || 'http://modx28.loc'
const pdf = process.argv[3]
const chatPage = process.argv[4] || '/admin/administrator/ai.html'
if (!pdf || !fs.existsSync(pdf)) { console.log('Передайте путь к PDF-проекту'); process.exit(1) }
const php = process.env.PHP || 'V:/OSPanel/modules/PHP-7.4/PHP/php.exe'
const root = process.env.MODX_ROOT || 'V:/OSPanel/home/modx28.loc/public'
const modx = (code) => execFileSync(php, ['-r', `define('MODX_API_MODE', true); require '${root}/index.php'; ${code}`]).toString().trim()

const { chromium } = await import(pathToFileURL(path.join(tools, 'GtsApiTests/node_modules/playwright/index.mjs')).href)
let fail = 0
const check = (name, ok, extra = '') => { console.log((ok ? 'OK   ' : 'FAIL ') + name + (extra ? '  [' + extra + ']' : '')); if (!ok) fail++ }
const question = 'В приложенном проекте найди воздуховоды системы П1В1 и перечисли до 10 разных размеров с длинами, как они подписаны. Коротко, списком.'

const browser = await chromium.launch()
try {
  const page = await (await browser.newContext({ viewport: { width: 1400, height: 950 } })).newPage()
  await page.goto(base + '/manager/')
  await page.fill('input[name="username"]', env.AI_USERNAME)
  await page.fill('input[name="password"]', env.AI_PASSWORD)
  await page.locator('button[type="submit"], input[type="submit"]').first().click()
  await page.waitForSelector('input[name="username"]', { state: 'detached', timeout: 20000 })
  await page.goto(base + chatPage, { waitUntil: 'domcontentloaded' })
  await page.waitForSelector('.gtsai-switch', { timeout: 30000 })
  await page.click('.gtsai-icon-btn[title="Новый чат"]')

  const t0 = Date.now()
  await page.setInputFiles('.gtsai input[type=file]', pdf)
  await page.waitForSelector('.gtsai-file--progress', { timeout: 15000 }).catch(() => {})
  await page.waitForFunction(() => !document.querySelector('.gtsai-file--progress') && document.querySelector('.gtsai-file'), null, { timeout: 300000 })
  const chip = (await page.textContent('.gtsai-file')) || ''
  const err0 = (await page.locator('.gtsai-error').count()) ? await page.textContent('.gtsai-error') : ''
  check('файл загружен кусками, у вложения число страниц', /\d+ стр\./.test(chip), (err0 || chip.replace(/\s+/g, ' ').trim()) + ', ' + Math.round((Date.now() - t0) / 1000) + ' с')

  const before = await page.locator('.gtsai-assistant').count()
  await page.fill('.gtsai-box textarea', question)
  await page.press('.gtsai-box textarea', 'Enter')
  await page.waitForFunction((n) => {
    if (document.querySelector('.gtsai-error')) return true
    const t = document.querySelector('.gtsai-box textarea')
    const all = document.querySelectorAll('.gtsai-assistant')
    return all.length > n && t && !t.disabled && all[all.length - 1].querySelector('.gtsai-md')?.textContent.trim()
  }, before, { timeout: 400000, polling: 1000 })
  const last = page.locator('.gtsai-assistant').last()
  const tools = await last.locator('.gtsai-tool-name').allTextContents()
  const text = ((await last.locator('.gtsai-md').textContent()) || '').replace(/\s+/g, ' ')
  const err = (await page.locator('.gtsai-error').count()) ? await page.textContent('.gtsai-error') : ''
  check('модель читала инструментами pdf_*', tools.some(t => /^pdf_(find|pages)$/.test(t)), tools.join(', ') || err)
  check('в ответе размеры воздуховодов (600x300 и т. п.)', /\d{3,4}\s*[xх×]\s*\d{3,4}/.test(text), err || text.slice(0, 300))
  if (process.env.DEBUG) console.log(text)
} finally {
  await browser.close()
  modx(`$modx->addPackage('gtsai', MODX_CORE_PATH . 'components/gtsai/model/'); $t = $modx->getTableName('gtsAIChat'); $u = (int)$modx->getObject('modUser', ['username' => 'ai'])->id; $modx->exec("UPDATE $t SET deleted = 1 WHERE user_id = $u AND title = " . $modx->quote('${question}'));`)
}
console.log(fail ? `\nПровалено: ${fail}` : '\nВсё прошло')
process.exit(fail ? 1 : 0)
