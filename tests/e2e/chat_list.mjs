// Чат ИИ под ai: файл без текста читается моделью, чат переименовывается из списка,
// список чатов в светлой и тёмной схемах (снимки в <папку>).
//   node tests/e2e/chat_list.mjs [<base>] [<папка снимков>]
// ⚠ Шлёт один настоящий запрос модели (крошечный файл) — копейки с подключения дева.
// Playwright — из Extras/GtsApiTests, логин ai — из Extras/.claude/ai_user.env.
import fs from 'fs'
import os from 'os'
import path from 'path'
import { pathToFileURL, fileURLToPath } from 'url'

const extras = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..')
const env = Object.fromEntries(fs.readFileSync(path.join(extras, '.claude/ai_user.env'), 'utf8')
  .split(/\r?\n/).filter(l => /=/.test(l)).map(l => { const i = l.indexOf('='); return [l.slice(0, i).trim(), l.slice(i + 1).trim()] }))
const base = process.argv[2] || 'http://modx.local'
const shots = process.argv[3] || ''
const chatPage = '/administrator/ai.html'

const { chromium } = await import(pathToFileURL(path.join(extras, 'GtsApiTests/node_modules/playwright/index.mjs')).href)
const browser = await chromium.launch()
const page = await (await browser.newContext({ viewport: { width: 1300, height: 900 } })).newPage()
const errs = []
page.on('pageerror', e => errs.push(String(e)))

let fail = 0
const check = (name, ok, extra = '') => { console.log((ok ? 'OK   ' : 'FAIL ') + name + (extra ? '  [' + extra + ']' : '')); if (!ok) fail++ }
const shot = async (name) => { if (shots) { fs.mkdirSync(shots, { recursive: true }); await page.screenshot({ path: path.join(shots, name) }) } }

await page.goto(base + '/manager/')
await page.fill('input[name="username"]', env.AI_USERNAME)
await page.fill('input[name="password"]', env.AI_PASSWORD)
await page.locator('button[type="submit"], input[type="submit"]').first().click()
await page.waitForSelector('input[name="username"]', { state: 'detached', timeout: 20000 })

await page.goto(base + chatPage, { waitUntil: 'domcontentloaded' })
await page.waitForSelector('.gtsai-switch', { timeout: 20000 })
check('переключатель чатов вместо select', await page.locator('select.gtsai-chats').count() === 0)
await page.click('.gtsai-icon-btn[title="Новый чат"]')
check('новый чат: подпись «Новый чат»', (await page.textContent('.gtsai-switch-text')).trim() === 'Новый чат')

// --- файл без текста ---------------------------------------------------
const word = 'ПЕЛИКАН' + Math.floor(Math.random() * 900 + 100)
const tmp = path.join(fs.mkdtempSync(path.join(os.tmpdir(), 'gtsai-')), 'kod.md')
fs.writeFileSync(tmp, `# Проверка\n\nКодовое слово: ${word}. Ответь одним этим словом.\n`)
await page.setInputFiles('.gtsai input[type=file]', tmp)
await page.waitForSelector('.gtsai-file', { timeout: 15000 })
check('кнопка отправки активна без текста', await page.isEnabled('.gtsai-send'))
await page.click('.gtsai-send')
await page.waitForSelector('.gtsai-send--stop', { timeout: 5000 }).catch(() => {})
await page.waitForSelector('.gtsai-send:not(.gtsai-send--stop)', { timeout: 120000 })
const answer = (await page.locator('.gtsai-assistant').last().textContent()) || ''
const err = (await page.locator('.gtsai-error').count()) ? await page.textContent('.gtsai-error') : ''
check('модель прочитала файл без текста', answer.includes(word), err || answer.slice(0, 120))
check('заголовок нового чата — имя файла', (await page.textContent('.gtsai-switch-text')).trim() === 'kod.md')

// --- переименование ----------------------------------------------------
const title = 'Проверка ' + word
await page.click('.gtsai-switch')
await page.waitForSelector('.gtsai-list-item--on')
await shot('list-light.png')
await page.click('.gtsai-list-item--on .gtsai-list-rename')
await page.fill('.gtsai-list-edit', title)
await page.press('.gtsai-list-edit', 'Enter')
await page.waitForTimeout(800)
check('новое имя в списке', (await page.textContent('.gtsai-list-item--on .gtsai-list-title')).trim() === title)
await page.keyboard.press('Escape')
await page.click('.gtsai-box textarea')
check('список закрылся по щелчку мимо', await page.locator('.gtsai-list').count() === 0)
check('новое имя на переключателе', (await page.textContent('.gtsai-switch-text')).trim() === title)

await page.reload({ waitUntil: 'domcontentloaded' })
await page.click('.gtsai-switch')
const titles = await page.locator('.gtsai-list-title').allTextContents()
check('имя сохранилось после перезагрузки', titles.map(t => t.trim()).includes(title))
await page.locator('.gtsai-list-item', { hasText: title }).click()
await page.waitForSelector('.gtsai-user')
check('в открытом заново чате видно вложение', ((await page.textContent('.gtsai-user')) || '').includes('📎 kod.md'))

// --- тёмная схема ------------------------------------------------------
await page.evaluate(() => document.documentElement.setAttribute('data-gts-scheme', 'dark'))
await page.click('.gtsai-switch')
await page.waitForSelector('.gtsai-list')
await shot('list-dark.png')
const bg = await page.$eval('.gtsai-list', el => getComputedStyle(el).backgroundColor)
const lum = (bg.match(/\d+/g) || [255, 255, 255]).slice(0, 3).reduce((a, b) => a + +b, 0) / 3
check('тёмная схема: фон списка тёмный', lum < 100, bg)

check('без ошибок страницы', !errs.length, errs.join(' | ').slice(0, 300))
await browser.close()
console.log(fail ? `\nПровалено: ${fail}` : '\nВсё прошло')
process.exit(fail ? 1 : 0)
