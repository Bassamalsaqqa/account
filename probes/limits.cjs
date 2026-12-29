'use strict'
// Hosted disposable ReleaseUi session only, after synthetic-fixtures.patch and settings-fixtures.patch.
const fs = require('node:fs')
const path = require('node:path')
const { execFileSync } = require('node:child_process')

const origin = 'http://127.0.0.1:8088'
const desktop = { width: 1363, height: 936 }
const sha40 = /^[0-9a-f]{40}$/
const wireUpdate = /^\/livewire(?:-[a-f0-9]{8})?\/update$/
const secretScan = /password|cookie|authorization:|CSRF_TOKEN|APP_KEY|eyJ[A-Za-z0-9_-]{40}|@|https?:\/\/|\/home\/|\/tmp\/|req_[a-f0-9]{32}/i
const pageLeakScan = /@|https?:\/\/|[A-Za-z0-9_-]{38,}|stack trace|traceback|exception|SQLSTATE|\/(?:home|tmp|var|vendor)\/|\.php:\d|APP_DEBUG|Whoops|dev_ui_tester/i
const read = f => fs.readFileSync(f, 'utf8')
const must = (ok, label = 'check failed') => { if (!ok) throw Error(label) }
const local = u => u.origin === origin && !u.username && !u.password
const sqlStr = s => "'" + String(s).replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'"

// Reuse the settings probe’s disposable session and read-only database checks.
function loadSession() {
  const log = read('serve.log')
  const get = key => {
    const hits = [...log.matchAll(new RegExp('^' + key + ': (.+)$', 'gm'))]
    must(hits.length === 1, 'unique serve log key')
    return hits[0][1]
  }
  must(/^SERVER_STARTED_OK$/m.test(log) && get('URL') === origin, 'loopback server required')
  const dir = get('STATE_DIR')
  const root = path.dirname(dir)
  must(path.dirname(root) === __dirname && /^session\.[a-zA-Z0-9]{8}$/.test(path.basename(root)), 'session root')
  must(/^release_ui_[a-f0-9]{16}$/.test(path.basename(dir)) && fs.realpathSync(dir) === dir, 'private state dir')
  const owned = f => {
    const s = fs.lstatSync(f)
    must(s.uid === process.getuid() && !(s.mode & 0o077), 'private ownership and mode')
    return s
  }
  must(owned(dir).isDirectory(), 'state dir')
  const privateJson = f => {
    must(owned(f).isFile(), 'private file')
    return JSON.parse(read(f))
  }
  const state = privateJson(path.join(dir, 'state.json'))
  const pid = get('SERVER_PID')
  const db = get('SCHEMA')
  must(
    state.port === 8088 && state.app_url === origin && state.state_dir === dir &&
    state.credential_file === path.join(dir, 'credentials.json') && state.schema === db &&
    /^accounting_p8_tmp_[a-f0-9]{12}$/.test(db) && /^[1-9]\d*$/.test(pid) && pid === String(state.server_pid),
    'supervisor state integrity'
  )

  const verifyServer = () => {
    must(fs.realpathSync('/proc/' + pid + '/cwd') === path.join(__dirname, 'app/public'), 'server cwd')
    must(
      read('/proc/' + pid + '/cmdline').split('\0').slice(1, 4).join(' ') ===
      '-S 127.0.0.1:8088 ' + path.join(__dirname, 'app/tests/Support/ReleaseUi/router.php'),
      'server cmdline'
    )
  }
  verifyServer()

  const user = privateJson(state.credential_file)
  const companyId = Number(state.fixtures.company_id)
  must(/^dev_ui_tester_[0-9a-f]{8}@example\.test$/.test(user.email) && user.email === state.user_email, 'owner fixture')
  must(Number.isInteger(companyId) && companyId > 0, 'company id')
  must(user.settings_actors &&
    user.settings_actors.viewer.email === 'settings.viewer.' + user.email &&
    user.settings_actors.mixed.email === 'settings.mixed.' + user.email &&
    user.settings_actors.doc_ai.email === 'settings.docai.' + user.email &&
    ['viewer', 'mixed', 'doc_ai'].every(k => String(user.settings_actors[k].password || '').length > 16),
    'settings mixed-grant actors')

  const base = process.env.MARIADB_ROOT
  must(base && path.isAbsolute(base) && fs.lstatSync(path.join(root, 'socket')).isSocket(), 'mariadb socket')
  const sql = query => {
    verifyServer()
    must(/^\s*SELECT\b/i.test(query) && !query.includes(';'), 'read-only select')
    return execFileSync(path.join(base, 'bin/mariadb'), [
      '--no-defaults', '--protocol=SOCKET', '--socket=' + path.join(root, 'socket'), '-NB', db,
      '-e', 'START TRANSACTION READ ONLY; ' + query + '; ROLLBACK'
    ], {
      encoding: 'utf8', timeout: 10000, stdio: ['ignore', 'pipe', 'pipe'],
      env: { ...process.env, LD_LIBRARY_PATH: path.join(base, 'lib/x86_64-linux-gnu') }
    }).trimEnd()
  }
  must(sql('SELECT @@datadir,@@port,DATABASE()') === path.join(root, 'data') + '/\t3342\t' + db, 'db identity')

  return { verifyServer, user, companyId, sql }
}

const ids = ['W017', 'W018', 'W029', 'W122']
const report = '/diagnostics/bug-reports', discard = '/assistant/memory/discard'
const data = '/settings?section=data', download = '/settings/company-data/download'
const out = 'limits-final'
const results = { candidate: process.env.CANDIDATE, executedWithoutErrors: false, totals: {}, locales: {} }
for (const lang of ['ar', 'en']) {
  const l = results.locales[lang] = { direction: lang === 'ar' ? 'rtl' : 'ltr', frames: {}, runs: [] }
  for (const id of ids) l[id] = { status: 'NOT_RUN', assertions: [], screenshots: [], exceptions: [] }
}

async function probe(browser, session, lang, viewer) {
  const { user, companyId, sql } = session
  const actor = viewer ? user.settings_actors.viewer : user
  const l = results.locales[lang]
  const run = { actor: viewer ? 'viewer' : 'owner', blocked: 0, runtimeErrors: 0 }
  l.runs.push(run)
  let row = viewer ? l.W029 : l.W017
  const check = (ok, label) => {
    row.assertions.push({ stage: run.actor, check: label, ok: !!ok })
    must(ok)
  }
  const ctx = await browser.newContext({ viewport: desktop, locale: lang === 'ar' ? 'ar-PS' : 'en-GB',
    timezoneId: 'Asia/Hebron', reducedMotion: 'reduce', serviceWorkers: 'block', acceptDownloads: false })
  try {
    await ctx.route('**/*', async route => {
      const r = route.request(), u = new URL(r.url())
      try {
        session.verifyServer()
        must(local(u))
        if (r.method() === 'GET') {
          must(!r.isNavigationRequest() || ['/', '/login', '/dashboard', '/invoices/create', '/settings',
            '/confirm-password', '/dev/ui'].includes(u.pathname))
        } else {
          must(r.method() === 'POST')
          if (wireUpdate.test(u.pathname)) {
            for (const c of r.postDataJSON().components) {
              must(Object.keys(c.updates || {}).every(k => k === 'password'))
              must(c.calls.every(x => ['$commit', '$refresh', 'prepareCompanyDataDownload', 'confirmPassword'].includes(x.method)))
            }
          } else must(['/locale', '/login', discard, report, download].includes(u.pathname))
        }
      } catch { run.blocked++; return route.abort() }
      return route.continue()
    })
    const p = await ctx.newPage()
    p.setDefaultTimeout(10000)
    p.on('pageerror', () => run.runtimeErrors++)
    p.on('download', d => { run.blocked++; d.cancel().catch(() => {}) })
    const el = s => p.locator(s)
    const localized = async () => check(await el('html').getAttribute('lang') === lang &&
      await el('html').evaluate(e => getComputedStyle(e).direction) === l.direction, 'Locale and direction')
    const go = async (url, status = 200) => {
      const r = await p.goto(origin + url)
      check(r.status() === status && p.url() === origin + url, 'Expected destination and HTTP ' + status)
    }
    const shot = async (name, selector) => {
      await localized()
      const region = el(selector)
      await region.waitFor()
      must(!pageLeakScan.test(await region.innerText()) && !await region.locator('code,input[type=password],iframe,canvas').count())
      const file = name + '__' + lang + '.png'
      await region.screenshot({ path: path.join(out, file), animations: 'disabled', caret: 'hide' })
      row.screenshots.push(file)
      l.frames[file] = { ...desktop, region: selector }
    }
    const post = (url, body = {}) => p.evaluate(async ([url, body]) => {
      const res = await fetch(url, { method: 'POST', redirect: 'error', headers: {
        Accept: 'application/json', 'Content-Type': 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content
      }, body: JSON.stringify(body) })
      if (res.headers.has('content-disposition') || res.headers.get('content-type')?.includes('zip')) {
        await res.body?.cancel()
        throw Error()
      }
      return res.status
    }, [url, body])
    const locale = async () => {
      if (await el('html').getAttribute('lang') !== lang) {
        await Promise.all([p.waitForEvent('load'), el(`form[action$="/locale"]:has(input[value="${lang}"]) button[type=submit]`).click()])
      }
      await localized()
    }
    await go('/login')
    await locale()
    if (!viewer) {
      check(await post(report) === 401, 'Guest reporting denied')
      row = l.W018
      check(await post(discard) === 401, 'Guest discard denied')
      row = l.W017
    }
    await el('#email').fill(actor.email)
    await el('#password').fill(actor.password)
    await Promise.all([p.waitForURL(origin + '/dashboard'), el('form:has(#email) button[type=submit]').click()])
    await locale()
    const uid = sql('SELECT id FROM users WHERE email=' + sqlStr(actor.email))
    must(/^\d+$/.test(uid))
    check(sql(`SELECT is_owner FROM company_user WHERE user_id=${uid} AND company_id=${companyId} AND status='active'`) === (viewer ? '0' : '1'), 'Active fixture role')
    if (!viewer) {
      const count = () => Number(sql('SELECT COUNT(*) FROM bug_reports'))
      const before = count()
      check(await post(report) === 409 && count() === before, 'Missing page context rejected without a report')
      const open = () => el('[data-report-problem-trigger]:visible').first().click()
      await open()
      const note = el('[data-pr-note]')
      await note.fill('QA')
      await el('[data-pr-submit]').click()
      await shot('W017-validation', '[data-pr-error]')
      const reportFrame = async state => {
        for (const size of [desktop,{width:390,height:844}]) {
          await p.setViewportSize(size)
          const dialog = el('#problem-reporter-dialog')
          must(!pageLeakScan.test(await dialog.innerText()) && !await dialog.locator('input[type=password],iframe,canvas').count())
          const file = 'W017-'+state+'__'+lang+'__'+size.width+'x'+size.height+'.png'
          check(await dialog.evaluate(d=>d.open && d.scrollWidth <= d.clientWidth+1), 'Bilingual report fits '+size.width+'px')
          await dialog.screenshot({path:path.join(out,file), animations:'disabled',caret:'hide'})
          row.screenshots.push(file)
          l.frames[file] = {...size,region:'report dialog'}
        }
        await p.setViewportSize(desktop)
      }
      check(await note.evaluate(n => n === document.activeElement), 'Invalid note receives focus')
      await reportFrame('invalid')
      await p.keyboard.press('Escape')
      await el('#problem-reporter-dialog').waitFor({ state: 'hidden' })
      check(count() === before, 'Cancel leaves intake unchanged')
      await open()
      check(await note.inputValue() === 'QA' && !await el('[data-pr-include]').isChecked(), 'Reopen retains draft with optional diagnostics off')
      await note.fill(lang === 'ar' ? 'اختبار نموذج المساعدة' : 'Synthetic help form test')
      const preserved = await note.inputValue()
      let unblock
      const held = new Promise(resolve=>{ unblock=resolve })
      await p.route(origin + report, async route => {
        await held
        await route.fulfill({status:503,contentType:'application/json',body:'{}'})
      }, {times:1})
      await el('[data-pr-submit]').click()
      try {
        await el('[data-pr-submit]:disabled').waitFor()
        check(await el('[data-pr-submit]').isDisabled() && count()===before,'Pending submit prevents duplicate intake')
        await reportFrame('pending')
      } finally { unblock() }
      await el('[data-pr-error]').waitFor()
      check(await note.inputValue()===preserved && await el('[data-pr-submit]').isEnabled() &&
        !await el('[data-pr-include]').isChecked() && count()===before,'Synthetic service failure preserves edits and consent for retry')
      await reportFrame('retry')
      const [r] = await Promise.all([p.waitForResponse(r => r.url() === origin + report), el('[data-pr-submit]').click()])
      await el('[data-pr-ref]').waitFor()
      const ref = await el('[data-pr-ref]').innerText()
      check(r.status() === 201 && /^[A-Z0-9]{26}$/i.test(ref) && count() === before + 1 &&
        sql(`SELECT COUNT(*) FROM bug_reports WHERE public_ref='${ref}' AND company_id=${companyId} AND reporter_user_id=${uid} AND effective_user_id=${uid} AND locale='${lang}' AND include_diagnostics=0 AND request_id IS NULL AND route_name IS NULL AND sanitized_context IS NULL AND failed_request_id IS NULL`) === '1', 'Receipt matches one scoped opt-out report')
      await shot('W017-received', '[data-pr-success] p:first-child')
      await reportFrame('success')
      await el('[data-pr-another]').click()
      check(await note.inputValue() === '', 'New report starts empty')
      await el('[data-pr-include]').check()
      await note.fill(lang === 'ar' ? 'اختبار إرفاق معلومات التشخيص' : 'Synthetic diagnostic consent test')
      const [consent] = await Promise.all([p.waitForResponse(r => r.url() === origin + report), el('[data-pr-submit]').click()])
      await el('[data-pr-ref]').waitFor()
      check(consent.status() === 201 && count() === before + 2 &&
        sql(`SELECT COUNT(*) FROM bug_reports WHERE company_id=${companyId} AND reporter_user_id=${uid} AND locale='${lang}' AND include_diagnostics=1 AND sanitized_context IS NOT NULL AND request_id IS NOT NULL`) === '1', 'Consent adds diagnostic context only to the second report')
      await p.keyboard.press('Escape')
      row.status = 'PASS'

      row = l.W018
      const token = require('node:crypto').randomUUID()
      const ai = () => sql('SELECT COUNT(*) FROM assistant_requests')
      const initial = ai()
      check(!await el('[data-assistant]').count() && initial === '0', 'Assistant unavailable with no requests')
      check(await post(discard) === 422, 'Missing token rejected')
      check(await post(discard, { token }) === 204 && await post(discard, { token }) === 204, 'Unknown token and repeat return no content')
      await go('/invoices/create?assistant=' + token, 403)
      await shot('W018-denied', '#error-title')
      await Promise.all([p.waitForURL(origin + '/dashboard'), el('main a[href="/"]').click()])
      check(ai() === initial, 'Home returns without an assistant request')
      row.status = 'PARTIAL'
      row.exceptions.push('Disabled AI. No issued form, beacon delivery or deletion of live memory tested.')

      row = l.W122
      check(/if \(app\(\)->environment\('local', 'testing'\)\) \{\s*Route::get\('dev\/ui'/.test(read('app/routes/web.php')), 'Local or testing registration guard in source')
      await go('/dev/ui')
      await shot('W122-local', 'main h1')
      check((await el('main h1').innerText()).includes('UI Specimen'), 'Local specimen rendered')
      row.status = 'PARTIAL'
      row.exceptions.push('Local server only. Nonlocal exclusion checked in source only. Specimen heading is English.')
    }

    row = l.W029
    const form = 'form[action$="' + download + '"]'
    if (!viewer) {
      await go(data)
      await shot('W029-gate', 'section[aria-labelledby=company-data-title]')
      check(!await el(form).count() && await post(download) === 423, 'Unconfirmed owner has no form and cannot export')
      await Promise.all([p.waitForURL(origin + '/confirm-password'), el('button[wire\\:click="prepareCompanyDataDownload"]').click()])
      await el('#password').fill(require('node:crypto').randomUUID())
      await el('form:has(#password) button[type=submit]').click()
      await el('#password-error[role=alert]').waitFor()
      check(await el('#password').getAttribute('aria-invalid') === 'true', 'Incorrect confirmation rejected inline')
      await p.goBack()
      await el('#company-data-title').waitFor()
      check(p.url() === origin + data && !await el(form).count(), 'Back cancels and preserves the locked section')
    } else {
      await go('/confirm-password')
      await el('#password').fill(actor.password)
      await Promise.all([p.waitForURL(origin + '/dashboard'), el('form:has(#password) button[type=submit]').click()])
      await el('main#app-main').waitFor()
      check(await post(download) === 403, 'Confirmed viewer cannot export')
      await go(data, 403)
      await shot('W029-denied', '#error-title')
      check(!await el(form).count(), 'Viewer denied the section and form')
      row.status = 'PARTIAL'
      row.exceptions.push('No confirmed owner export or archive delivery attempted.')
    }
    check(!run.blocked && !run.runtimeErrors, 'No unexpected requests, downloads or page exceptions')
  } catch (e) {
    row.status = 'FAIL'
    row.exceptions.push('Stopped at probe line ' + (e.stack?.match(/limits\.cjs:(\d+)/)?.[1] || 'unknown'))
    throw e
  } finally { await ctx.close() }
}

async function main() {
  must(sha40.test(results.candidate) && process.argv[2] === out)
  fs.mkdirSync(out, { mode: 0o700 })
  let browser
  try {
    const session = loadSession()
    browser = await require('./browser.cjs')()
    for (const lang of ['ar', 'en']) for (const viewer of [false, true]) await probe(browser, session, lang, viewer)
    results.executedWithoutErrors = true
  } finally {
    if (browser) await browser.close()
    const rows = Object.values(results.locales).flatMap(l => ids.map(id => l[id]))
    const count = status => rows.filter(r => r.status === status).length
    results.totals = { assertions: rows.reduce((n, r) => n + r.assertions.length, 0), failures: count('FAIL'), partial: count('PARTIAL'), unrun: count('NOT_RUN') }
    const json = JSON.stringify(results, null, 2)
    must(!secretScan.test(json))
    fs.writeFileSync(path.join(out, 'results.json'), json + '\n', { mode: 0o600 })
  }
}
main().catch(() => { process.exitCode = 1 })
