'use strict'

// Independent scoped verification harness for:
// - J28 (Employee statement, authorized advance, salary allocation preview, exact due, denied views; W104-W110)
// - J26 (Transfers, cheque forms, deposit, clearance, return and cancellation; W093-W098)
// - J20 (Cancel reviewed corrections, then reverse only the newly posted synthetic transfer)
// - J45 (Company Viewer reads that posted transfer, then the owner reverses it by keyboard)
// Runs on a disposable loopback ReleaseUi session after synthetic-fixtures.patch + funds-fixtures.patch.
// Never point at a shared or hosted environment. No external requests or direct database writes.
const fs = require('node:fs')
const path = require('node:path')
const assert = require('node:assert/strict')
const { execFileSync } = require('node:child_process')

const origin = 'http://127.0.0.1:8088'
const desktop = { width: 1363, height: 936 }
const mobile = { width: 390, height: 844 }
const sizes = [desktop, mobile]
const ids = ['J28', 'J26', 'J20', 'J45', 'W093', 'W094', 'W095', 'W096', 'W097', 'W098', 'W104', 'W107', 'W108', 'W109', 'W110']
const ulid = /^[0-7][0-9A-HJKMNP-TV-Z]{25}$/
const sha40 = /^[0-9a-f]{40}$/
const isoDate = /^\d{4}-\d\d-\d\d$/
const wireUpdate = /^\/livewire(?:-[a-f0-9]{8})?\/update$/
const nativePosts = new Set(['/login', '/logout', '/locale'])
const errHeading = {
  403: ['غير مسموح بالوصول', 'Access denied'],
  404: ['الصفحة غير موجودة', 'Page not found']
}
const secretScan = /password|cookie|authorization:|CSRF_TOKEN|APP_KEY|eyJ[A-Za-z0-9_-]{40}|@|https?:\/\/|\/home\/|\/tmp\/|req_[a-f0-9]{32}/i
const pageLeakScan = /@|https?:\/\/|[A-Za-z0-9_-]{38,}|stack trace|traceback|exception|SQLSTATE|\/(?:home|tmp|var|vendor)\/|\.php:\d|APP_DEBUG|Whoops|dev_ui_tester/i
const read = f => fs.readFileSync(f, 'utf8')
const must = ok => { if (!ok) throw Error('check failed') }
const local = u => u.origin === origin && !u.username && !u.password
const sqlStr = v => "'" + String(v).replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'"
const clean = s => String(s || '').trim().replace(/\s+/g, ' ')
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b)
const exact = s => {
  assert.match(String(s), /^-?\d+(?:\.\d+)?$/)
  const str = String(s)
  return str.includes('.') ? str.replace(/0+$/, '').replace(/\.$/, '') : str
}
const shiftIsoDate = (dateStr, days) => {
  assert.match(dateStr, isoDate)
  const [y, m, d] = dateStr.split('-').map(Number)
  const dt = new Date(Date.UTC(y, m - 1, d + days))
  return dt.toISOString().slice(0, 10)
}

const phaseMethods = {
  setup: new Set([]),
  j28_advance: new Set(['$set', '$commit', '$refresh', 'save', 'reviewAdvance']),
  j28_salary_preview: new Set(['$set', '$commit', '$refresh']),
  j28_salary_pay_view: new Set(['$set', '$commit', '$refresh']),
  j28_detail_review: new Set(['$set', '$commit', '$refresh', 'openReversalReview', 'closeReversalReview']),
  j26_invalid: new Set(['$set', '$commit', '$refresh', 'save']),
  j26_transfer: new Set(['$set', '$commit', '$refresh', 'save']),
  j26_transfer_review: new Set(['$set', '$commit', '$refresh', 'openReversalReview', 'closeReversalReview']),
  j26_check_incoming: new Set(['$set', '$commit', '$refresh', 'save']),
  j26_check_outgoing: new Set(['$set', '$commit', '$refresh', 'save']),
  j26_check_detail: new Set(['$set', '$commit', '$refresh']),
  j26_index: new Set(['$set', '$commit', '$refresh', 'setAttention', 'resetFilters']),
  j20_review: new Set(['$set', '$commit', '$refresh', 'openReversalReview', 'closeReversalReview']),
  j20_confirm: new Set(['confirmReversalReview']),
  j26_transition: new Set(['recordTransition']),
  denied: new Set(['$set', '$commit', '$refresh'])
}

const localeSpecs = {
  ar: {
    ix: 0,
    dir: 'rtl',
    browserLocale: 'ar-PS',
    companyName: 'شركة الأفق للاختبار',
    closeLabel: 'إغلاق',
    cashLabel: 'الصندوق',
    bankIlsLabel: 'بنك الأفق التجاري',
    bankUsdLabel: 'بنك الأفق بالدولار',
    customerLabel: 'شركة التجارة الحديثة',
    vendorLabel: 'مورد التوريدات الشاملة',
    seededEmployeeName: 'خالد عبد الله',
    employeeKey: 'employee_ar',
    employeeCode: 'EMP-J28-AR',
    employeeName: 'سامي منصور',
    employeeDefaultSalary: '2500.00',
    employeeDefaultSalaryFormatted: '2,500.00',
    advanceAmount: '125.00',
    advanceNote: 'سلفة موظف اصطناعية J28 AR',
    advanceExcess: '200.00',
    advanceApplied: '50.00',
    bonus: '100.00',
    deduction: '25.00',
    expectedEarned: '2,575.00',
    expectedNetPayable: '2,525.00',
    transferAmount: '10.00',
    transferNote: 'تحويل نقدي إلى بنكي تجريبي J26 AR',
    checkInNumber: 'IJ-IN-AR',
    checkInAmount: '20.00',
    checkInBankName: 'بنك فلسطين التجريبي',
    checkInDrawer: 'ساحب تجريبي وارد AR',
    checkInNotes: 'شيك وارد اصطناعي J26 AR',
    checkOutNumber: 'IJ-OUT-AR',
    checkOutAmount: '15.00',
    checkOutBankName: 'بنك الأفق التجاري',
    checkOutDrawer: 'محرر تجريبي صادر AR',
    checkOutNotes: 'شيك صادر اصطناعي J26 AR',
    labels: {
      incomingParty: 'من الزبون',
      outgoingParty: 'إلى المورّد',
      incomingDate: 'تاريخ الاستلام',
      outgoingDate: 'تاريخ الإصدار',
      incomingFrom: 'من',
      outgoingTo: 'إلى',
      postedMoney: 'مسجل',
      reverseTransfer: 'عكس التحويل',
      transferAccounts: ['من حساب', 'إلى حساب'],
      postedExpense: 'مسجّل',
      sharedAmount: 'المبلغ المرسل والمستلم',
      differentAccounts: 'اختر حسابًا آخر لاستلام المبلغ.',
      advanceExcessMsg: 'أدخل مبلغًا لا يتجاوز المتبقي من السلفة.',
      ratePositive: 'أدخل سعر صرف أكبر من صفر.',
      amountGtZero: 'أكبر من 0',
      afterOrEqual: 'لاحقاً أو مطابقاً',
      reviewSalary: 'راجع فترة الراتب والخصومات والسلف.',
      reviewPayment: 'راجع تاريخ الدفع والمبلغ المتبقي من كل راتب.',
      allocationRequired: 'يجب تحديد قسط مدفوع لواحد على الأقل من قيود الرواتب المستحقة.',
      overpaid: 'أدخل مبلغًا لا يتجاوز المتبقي من الراتب.',
      resetIncoming: 'مُسحت مبالغ الفواتير عند تغيير العملة',
      resetOutgoing: 'أُلغي اختيار البنك ومُسحت مبالغ الفواتير عند تغيير العملة',
      reviewTitle: 'مراجعة العكس',
      salaryBlocked: 'لا يمكن عكس قيد راتب عليه سندات صرف رواتب قائمة، اعكس سندات الصرف أولاً.',
      reviewBlocked: 'العكس ممنوع بسبب شيك أو تخصيص مرتبط فعّال',
      effectCustomer: 'عكس كامل سند القبض',
      effectVendor: 'عكس كامل الدفعة',
      effectExpense: 'عكس المصروف',
      effectTransfer: 'يرجع مبلغ المصدر لحسابه',
      effectAdvance: 'عكس السلفة',
      effectSalaryPayment: 'عكس دفعة الراتب',
      confirmTransfer: 'تسجيل التحويل الآن؟',
      confirmIncoming: 'تسجيل الشيك كدفعة من الزبون؟',
      confirmOutgoing: 'تسجيل الشيك كدفعة للمورّد؟',
      returnConfirm: 'تسجيل الشيك كمرتجع وعكس العملية المرتبطة به؟',
      status: { received: 'في الحافظة', deposited: 'مودع', cleared: 'محصّل', returned: 'مرتجع', issued: 'صادر', cancelled: 'ملغى', reversed: 'معكوس' },
      prompt: {
        deposit: 'تسجيل إيداع الشيك في هذا البنك؟ سيُضاف المبلغ إلى الحساب نفسه عند التحصيل.',
        clear: 'تأكيد تسوية الشيك في البنك؟',
        return: 'إرجاع الشيك وعكس التحصيل البنكي ودفعة الزبون معًا؟',
        cancel: 'إلغاء الشيك وعكس العملية المرتبطة به؟'
      },
      depositHelp: 'اختر البنك الذي أودعت فيه الشيك. لا يزيد رصيد الحساب إلا عند التحصيل.',
      clearHelp: 'أكّد التحصيل فقط بعد أن يضيف البنك المبلغ إلى حسابك.',
      undoCleared: 'إرجاع الشيك يعكس التحصيل البنكي ودفعة الزبون معًا.',
      undo: 'كلا الخيارين يعكس العملية المرتبطة بالشيك.',
      tooEarly: 'اختر تاريخًا للتحصيل أو الصرف يوافق تاريخ الاستحقاق أو يليه.',
      returnCheck: 'إرجاع الشيك',
      reversalDate: 'تاريخ عكس التحويل',
      reversedVendor: 'ملغى (معكوس)',
      originalAmount: 'المبلغ الأصلي',
      moneyIn: 'دخل إلى الحساب',
      moneyOut: 'خرج من الحساب',
      otherActions: 'إرجاع الشيك أو إلغاؤه',
      confirmReversalBtn: 'تأكيد العكس',
      customerReceipt: 'قبض من زبون',
      vendorPayment: 'دفع لمورّد'
    }
  },
  en: {
    ix: 1,
    dir: 'ltr',
    browserLocale: 'en-GB',
    companyName: 'Horizon Test Trading',
    closeLabel: 'Close',
    cashLabel: 'Cash',
    bankIlsLabel: 'Horizon Commercial Bank',
    bankUsdLabel: 'Horizon USD Bank',
    customerLabel: 'Modern Trade Customer',
    vendorLabel: 'Global Supplies Vendor',
    seededEmployeeName: 'خالد عبد الله',
    employeeKey: 'employee_en',
    employeeCode: 'EMP-J28-EN',
    employeeName: 'Nabil Haddad',
    employeeDefaultSalary: '2600.00',
    employeeDefaultSalaryFormatted: '2,600.00',
    advanceAmount: '140.00',
    advanceNote: 'Synthetic J28 EN employee advance',
    advanceExcess: '220.00',
    advanceApplied: '60.00',
    bonus: '100.00',
    deduction: '40.00',
    expectedEarned: '2,660.00',
    expectedNetPayable: '2,600.00',
    transferAmount: '12.00',
    transferNote: 'Synthetic J26 EN cash to bank transfer',
    checkInNumber: 'IJ-IN-EN',
    checkInAmount: '25.00',
    checkInBankName: 'Synthetic Bank of Palestine',
    checkInDrawer: 'Synthetic Incoming Drawer EN',
    checkInNotes: 'Synthetic J26 EN incoming check',
    checkOutNumber: 'IJ-OUT-EN',
    checkOutAmount: '18.00',
    checkOutBankName: 'Horizon Commercial Bank',
    checkOutDrawer: 'Synthetic Outgoing Drawer EN',
    checkOutNotes: 'Synthetic J26 EN outgoing check',
    labels: {
      incomingParty: 'From customer',
      outgoingParty: 'To supplier',
      incomingDate: 'Date received',
      outgoingDate: 'Date issued',
      incomingFrom: 'From',
      outgoingTo: 'To',
      postedMoney: 'Posted',
      reverseTransfer: 'Reverse transfer',
      transferAccounts: ['From account', 'To account'],
      postedExpense: 'Recorded',
      sharedAmount: 'Amount sent and received',
      differentAccounts: 'Choose a different receiving account.',
      advanceExcessMsg: 'Enter no more than the remaining advance.',
      ratePositive: 'Enter an exchange rate greater than zero.',
      amountGtZero: 'greater than 0',
      afterOrEqual: 'after or equal',
      reviewSalary: 'Check the salary period, deductions and advances.',
      reviewPayment: 'Check the payment date and the amount remaining on each salary.',
      allocationRequired: 'Allocate a payment to at least one outstanding salary entry.',
      overpaid: 'Enter no more than the remaining salary.',
      resetIncoming: 'Changing currency cleared the invoice amounts.',
      resetOutgoing: 'Changing currency reset the bank and invoice amounts.',
      reviewTitle: 'Review reversal',
      salaryBlocked: 'Cannot reverse a salary entry with active salary payments. Reverse payments first.',
      reviewBlocked: 'This reversal is blocked by a check or an active dependent allocation',
      effectCustomer: 'Reverse the entire receipt',
      effectVendor: 'Reverse the entire payment',
      effectExpense: 'Reverse this expense',
      effectTransfer: 'Return the source amount to its account',
      effectAdvance: 'Reverse this advance',
      effectSalaryPayment: 'Reverse this salary payment',
      confirmTransfer: 'Record this transfer now?',
      confirmIncoming: 'Record this check as a customer payment?',
      confirmOutgoing: 'Record this check as a supplier payment?',
      returnConfirm: 'Mark this check as returned and reverse the linked transaction?',
      status: { received: 'In hand', deposited: 'Deposited', cleared: 'Cleared', returned: 'Returned', issued: 'Issued', cancelled: 'Cancelled', reversed: 'Reversed' },
      prompt: {
        deposit: 'Record the deposit with this bank? The same account will receive the money when the check clears.',
        clear: 'Confirm bank settlement of this check?',
        return: 'Return this check and reverse both the bank settlement and the customer receipt?',
        cancel: 'Cancel this check and reverse the linked transaction?'
      },
      depositHelp: 'Choose the bank that received the check. Deposit alone does not increase the bank balance.',
      clearHelp: 'Confirm only after the bank has added the money to your account.',
      undoCleared: 'Returning this check reverses both the bank deposit settlement and the customer payment.',
      undo: 'Both actions reverse the linked transaction.',
      tooEarly: 'Choose a clearing date on or after the due date.',
      returnCheck: 'Return check',
      reversalDate: 'Reversed on',
      reversedVendor: 'Reversed',
      originalAmount: 'Original amount',
      moneyIn: 'Money in',
      moneyOut: 'Money out',
      otherActions: 'Return or cancel check',
      confirmReversalBtn: 'Confirm reversal',
      customerReceipt: 'Customer receipt',
      vendorPayment: 'Supplier payment'
    }
  }
}

function loadSession() {
  const log = read('serve.log')
  const get = key => {
    const hits = [...log.matchAll(new RegExp('^' + key + ': (.+)$', 'gm'))]
    must(hits.length === 1)
    return hits[0][1]
  }
  must(/^SERVER_STARTED_OK$/m.test(log) && get('URL') === origin)
  const dir = get('STATE_DIR')
  const root = path.dirname(dir)
  must(path.dirname(root) === __dirname && /^session\.[a-zA-Z0-9]{8}$/.test(path.basename(root)))
  must(/^release_ui_[a-f0-9]{16}$/.test(path.basename(dir)) && fs.realpathSync(dir) === dir)
  const owned = f => {
    const s = fs.lstatSync(f)
    must(s.uid === process.getuid() && !(s.mode & 0o077))
    return s
  }
  must(owned(dir).isDirectory())
  const privateJson = f => {
    must(owned(f).isFile())
    return JSON.parse(read(f))
  }
  const state = privateJson(path.join(dir, 'state.json'))
  const pid = get('SERVER_PID')
  const db = get('SCHEMA')
  must(state.port === 8088 && state.app_url === origin && state.state_dir === dir &&
    state.credential_file === path.join(dir, 'credentials.json') && state.schema === db &&
    /^accounting_p8_tmp_[a-f0-9]{12}$/.test(db) && /^[1-9]\d*$/.test(pid) && pid === String(state.server_pid))

  const verifyServer = () => {
    must(fs.realpathSync('/proc/' + pid + '/cwd') === path.join(__dirname, 'app/public'))
    must(read('/proc/' + pid + '/cmdline').split('\0').slice(1, 4).join(' ') ===
      '-S 127.0.0.1:8088 ' + path.join(__dirname, 'app/tests/Support/ReleaseUi/router.php'))
  }
  verifyServer()

  const user = privateJson(state.credential_file)
  const fx = state.fixtures
  const companyId = Number(fx.company_id)
  must(/^dev_ui_tester_[0-9a-f]{8}@example\.test$/.test(user.email) && user.email === state.user_email)
  must(Number.isInteger(companyId) && companyId > 0)
  for (const key of ['employee', 'transfer', 'expense', 'customer_payment', 'vendor_payment', 'sales_invoice', 'purchase', 'customer', 'vendor']) {
    must(fx[key] && ulid.test(fx[key].public_id))
  }
  must(Number.isInteger(Number(fx.payroll_salary_entry?.id)) && Number(fx.payroll_salary_entry.id) > 0)
  must(Number.isInteger(Number(fx.payroll_salary_payment?.id)) && Number(fx.payroll_salary_payment.id) > 0)

  const hasFundsFixtures = Boolean(fx.funds_qa && user.funds_qa)
  if (hasFundsFixtures) {
    for (const k of ['bank_ils', 'bank_usd', 'cash_ils', 'employee_ar', 'employee_en', 'employee_unpaid']) {
      must(fx.funds_qa[k] && ulid.test(fx.funds_qa[k].public_id) && Number(fx.funds_qa[k].id) > 0)
    }
    const { employee_unpaid, unpaid_entry } = fx.funds_qa
    must([employee_unpaid.id, unpaid_entry?.id].every(id => /^[1-9]\d*$/.test(String(id))))
    must(/^SAL-\d+-\d+$/.test(unpaid_entry.salary_number))
    must(![fx.employee, fx.funds_qa.employee_ar, fx.funds_qa.employee_en].some(e => String(e.id) === String(employee_unpaid.id)))
    must(String(unpaid_entry.id) !== String(fx.payroll_salary_entry.id))
    must(ulid.test(fx.funds_qa.other_company_public_id))
    for (const [role, prefix] of Object.entries({
      restricted: 'fndrestricted', advance_only: 'fndadvonly', check_incoming_only: 'fndchkin', viewer: 'fndviewer', foreign_owner: 'fndforeign'
    })) {
      const a = user.funds_qa[role]
      must(a && typeof a.email === 'string' && a.email.endsWith('@example.test') &&
        a.email === prefix + '.' + user.email &&
        typeof a.secret === 'string' && a.secret.length >= 16)
    }
  }

  const base = process.env.MARIADB_ROOT
  must(base && path.isAbsolute(base) && fs.lstatSync(path.join(root, 'socket')).isSocket())
  const sql = query => {
    verifyServer()
    must(/^\s*SELECT\b/i.test(query) && !query.includes(';'))
    return execFileSync(path.join(base, 'bin/mariadb'), [
      '--no-defaults', '--protocol=SOCKET', '--socket=' + path.join(root, 'socket'), '-NB', db,
      '-e', 'START TRANSACTION READ ONLY; ' + query + '; ROLLBACK'
    ], {
      encoding: 'utf8', timeout: 10000, stdio: ['ignore', 'pipe', 'pipe'],
      env: { ...process.env, LD_LIBRARY_PATH: path.join(base, 'lib/x86_64-linux-gnu') }
    }).trimEnd()
  }
  must(sql('SELECT @@datadir,@@port,DATABASE()') === path.join(root, 'data') + '/\t3342\t' + db)

  const counts = () => {
    const tables = [
      'employee_advances', 'salary_entries', 'salary_payments', 'salary_payment_allocations',
      'money_transfers', 'checks', 'check_events',
      'customer_payments', 'vendor_payments', 'expenses',
      'posting_batches', 'posting_lines'
    ]
    const parts = tables.map(t => `(SELECT COUNT(*) FROM ${t} WHERE company_id=${companyId})`)
    const row = sql('SELECT ' + parts.join(',')).split('\t')
    must(row.length === tables.length && row.every(n => /^\d+$/.test(n)))
    return Object.fromEntries(tables.map((t, i) => [t, Number(row[i])]))
  }

  const advanceRecordByNote = note => {
    const raw = sql(
      `SELECT JSON_OBJECT('id',a.id,'public_id',a.public_id,'advance_number',a.advance_number,` +
      `'employee_id',a.employee_id,'currency_code',a.currency_code,'amount',CAST(a.amount AS CHAR),` +
      `'base_amount',CAST(a.base_amount AS CHAR),'payment_method',a.payment_method,'status',a.status,` +
      `'money_account_id',a.money_account_id,'notes',a.notes,'check_id',a.check_id,` +
      `'batch_lines',(SELECT COUNT(*) FROM posting_lines l WHERE l.posting_batch_id=a.posting_batch_id AND l.company_id=a.company_id),` +
      `'batch_debit',CAST((SELECT SUM(l.debit_base) FROM posting_lines l WHERE l.posting_batch_id=a.posting_batch_id AND l.company_id=a.company_id) AS CHAR),` +
      `'batch_credit',CAST((SELECT SUM(l.credit_base) FROM posting_lines l WHERE l.posting_batch_id=a.posting_batch_id AND l.company_id=a.company_id) AS CHAR)` +
      `) FROM employee_advances a WHERE a.company_id=${companyId} AND a.notes=${sqlStr(note)}`
    )
    must(raw.length > 0 && !raw.includes('\n'))
    return JSON.parse(raw)
  }

  const transferRecord = publicId => {
    must(ulid.test(publicId))
    const raw = sql(
      `SELECT JSON_OBJECT('id',t.id,'public_id',t.public_id,'transfer_number',t.transfer_number,` +
      `'from_money_account_id',t.from_money_account_id,'to_money_account_id',t.to_money_account_id,` +
      `'from_currency_code',t.from_currency_code,'to_currency_code',t.to_currency_code,` +
      `'from_amount',CAST(t.from_amount AS CHAR),'to_amount',CAST(t.to_amount AS CHAR),` +
      `'is_reversed',t.is_reversed,'notes',t.notes,` +
      `'created_by',t.created_by,'transfer_date',t.transfer_date,'posting_batch_id',t.posting_batch_id,` +
      `'reversal_date',t.reversal_date,'reversal_reason',t.reversal_reason,'reversed_by',t.reversed_by,` +
      `'reversal_posting_batch_id',t.reversal_posting_batch_id,` +
      `'batch_lines',(SELECT COUNT(*) FROM posting_lines l WHERE l.posting_batch_id=t.posting_batch_id AND l.company_id=t.company_id),` +
      `'batch_debit',CAST((SELECT SUM(l.debit_base) FROM posting_lines l WHERE l.posting_batch_id=t.posting_batch_id AND l.company_id=t.company_id) AS CHAR),` +
      `'batch_credit',CAST((SELECT SUM(l.credit_base) FROM posting_lines l WHERE l.posting_batch_id=t.posting_batch_id AND l.company_id=t.company_id) AS CHAR)` +
      `) FROM money_transfers t WHERE t.company_id=${companyId} AND t.public_id=${sqlStr(publicId)}`
    )
    must(raw.length > 0 && !raw.includes('\n'))
    return JSON.parse(raw)
  }

  const checkRecord = publicId => {
    must(ulid.test(publicId))
    const raw = sql(
      `SELECT JSON_OBJECT('id',c.id,'public_id',c.public_id,'direction',c.direction,'check_number',c.check_number,` +
      `'status',c.status,'currency_code',c.currency_code,'amount',CAST(c.amount AS CHAR),` +
      `'bank_name',c.bank_name,'drawer',c.drawer,'notes',c.notes,` +
      `'drawn_money_account_id',c.drawn_money_account_id,` +
      `'created_by',c.created_by,'customer_id',c.customer_id,'vendor_id',c.vendor_id,` +
      `'received_issued_date',DATE_FORMAT(c.received_issued_date,'%Y-%m-%d'),` +
      `'due_date',DATE_FORMAT(c.due_date,'%Y-%m-%d'),` +
      `'customer_payment_id',(SELECT id FROM customer_payments cp WHERE cp.company_id=c.company_id AND cp.check_id=c.id),` +
      `'customer_payment_public_id',(SELECT public_id FROM customer_payments cp WHERE cp.company_id=c.company_id AND cp.check_id=c.id),` +
      `'vendor_payment_id',(SELECT id FROM vendor_payments vp WHERE vp.company_id=c.company_id AND vp.check_id=c.id),` +
      `'vendor_payment_public_id',(SELECT public_id FROM vendor_payments vp WHERE vp.company_id=c.company_id AND vp.check_id=c.id),` +
      `'event_count',(SELECT COUNT(*) FROM check_events e WHERE e.company_id=c.company_id AND e.check_id=c.id)` +
      `) FROM checks c WHERE c.company_id=${companyId} AND c.public_id=${sqlStr(publicId)}`
    )
    must(raw.length > 0 && !raw.includes('\n'))
    return JSON.parse(raw)
  }

  const accountIdByTypeCurrency = (type, currency) => {
    const raw = sql(
      `SELECT id FROM money_accounts WHERE company_id=${companyId} AND account_type=${sqlStr(type)} AND currency_code=${sqlStr(currency)} AND is_active=1 AND deleted_at IS NULL ORDER BY id LIMIT 1`
    )
    must(/^[1-9]\d*$/.test(raw))
    return raw
  }

  const partyId = (table, publicId) => {
    must(['customers', 'vendors'].includes(table) && ulid.test(publicId))
    const raw = sql(`SELECT id FROM ${table} WHERE company_id=${companyId} AND public_id=${sqlStr(publicId)}`)
    must(/^[1-9]\d*$/.test(raw))
    return raw
  }

  const recordStatus = (table, idOrPublicId, byPublicId = false) => {
    const allowed = new Set(['customer_payments', 'vendor_payments', 'expenses', 'money_transfers', 'employee_advances', 'salary_entries', 'salary_payments', 'checks'])
    must(allowed.has(table))
    const where = byPublicId ? (must(ulid.test(idOrPublicId)), `public_id=${sqlStr(idOrPublicId)}`) : (must(/^[1-9]\d*$/.test(String(idOrPublicId))), `id=${Number(idOrPublicId)}`)
    const col = ['customer_payments', 'vendor_payments', 'money_transfers'].includes(table) ? 'is_reversed' : 'status'
    return sql(`SELECT ${col} FROM ${table} WHERE company_id=${companyId} AND ${where}`)
  }

  return {
    verifyServer, user, fx, companyId, hasFundsFixtures,
    sql, counts, advanceRecordByNote, transferRecord, checkRecord,
    accountIdByTypeCurrency, partyId, recordStatus
  }
}

function settlementEvidence(session, check, cashId, bankId) {
  const { sql, companyId: cid } = session
  const id = value => {
    must(/^[1-9]\d*$/.test(String(value)))
    return String(value)
  }
  const owner = id(sql(`SELECT u.id FROM users u JOIN company_user m ON m.user_id=u.id
    WHERE m.company_id=${cid} AND m.status='active' AND m.is_owner=1
    AND u.name='UI Release Tester' AND u.email=${sqlStr(session.user.email)}`))
  const ledger = {}
  for (const [key, moneyId] of [['cash', cashId], ['bank', bankId]]) {
    const fx = session.fx.funds_qa[key + '_ils']
    must(String(fx.id) === moneyId)
    ledger[key] = id(sql(`SELECT ledger_account_id FROM money_accounts WHERE company_id=${cid}
      AND id=${id(moneyId)} AND public_id=${sqlStr(fx.public_id)} AND currency_code='ILS' AND account_type=${sqlStr(key)}`))
  }
  for (const key of ['checks_in_hand', 'checks_issued', 'accounts_receivable', 'accounts_payable']) {
    ledger[key] = id(sql(`SELECT id FROM ledger_accounts WHERE company_id=${cid} AND system_key=${sqlStr(key)}`))
  }
  check(new Set(Object.values(ledger)).size === 6, 'Synthetic owner and distinct same-company cash, bank and control ledgers verified')

  const delta = (before, expected = {}) => {
    const after = session.counts()
    check(Object.keys(before).every(t => after[t] === before[t] + (expected[t] || 0)),
      'Only the expected business rows were appended', { expected })
  }

  // Match both sides in exact decimal strings. A balanced total alone cannot
  // distinguish a debit to the wrong account or a duplicate balanced entry.
  const posting = (batchId, source, sourceId, date, amount, debit, credit, reversedBy = null) => {
    const batch = id(batchId)
    must(isoDate.test(date))
    const inverseOf = source === 'reversal' ? id(sourceId) : 'NULL'
    const changedBy = reversedBy === null ? 'NULL' : id(reversedBy)
    const header = sql(`SELECT COUNT(*) FROM posting_batches WHERE company_id=${cid} AND id=${batch}
      AND source_type=${sqlStr(source)} AND source_id=${id(sourceId)} AND posting_date=${sqlStr(date)}
      AND status=${sqlStr(reversedBy === null ? 'posted' : 'reversed')} AND posted_by=${owner}
      AND transaction_currency_code='ILS' AND base_currency_code='ILS' AND exchange_rate=1
      AND reversal_of_id <=> ${inverseOf} AND reversed_by_batch_id <=> ${changedBy}`)
    check(header === '1', 'Journal has the expected company, owner, source, date, status and reversal links', { source })
    const lines = sql(`SELECT id,line_number,ledger_account_id,debit_base,credit_base,transaction_amount,transaction_currency_code,exchange_rate
      FROM posting_lines WHERE company_id=${cid} AND posting_batch_id=${batch} ORDER BY line_number`)
      .split('\n').map(row => row.split('\t'))
    const side = (key, dr, cr) => lines.find(l => l[2] === ledger[key] &&
      exact(l[3]) === exact(dr) && exact(l[4]) === exact(cr) && exact(l[5]) === exact(amount) &&
      l[6] === 'ILS' && exact(l[7]) === '1')
    const dr = side(debit, amount, '0'), cr = side(credit, '0', amount)
    check(lines.length === 2 && dr && cr && dr !== cr, 'One exact debit and one exact credit on the required ledgers',
      { source, debit, credit, amount, currency: 'ILS' })
    return { batch, source, sourceId, date, amount, debit, credit, lines, debitLine: id(dr[0]), creditLine: id(cr[0]) }
  }
  const inverse = (original, batchId, date) => {
    const { batch, source, sourceId, amount, debit, credit } = original
    const historical = posting(batch, source, sourceId, original.date, amount, debit, credit, id(batchId))
    const reversal = posting(batchId, 'reversal', batch, date, amount, credit, debit)
    check(JSON.stringify(original.lines) === JSON.stringify(historical.lines) &&
      original.lines.every((line, i) => line[1] === reversal.lines[i][1] && line[2] === reversal.lines[i][2]) &&
      sql(`SELECT COUNT(*) FROM posting_batches WHERE company_id=${cid} AND reversal_of_id=${batch}`) === '1',
    'Original lines unchanged and exactly one linked inverse with corresponding line numbers', { source })
    return reversal
  }
  const payment = record => {
    const kind = record.direction === 'incoming' ? 'customer' : 'vendor'
    const key = kind + '_payment'
    const raw = sql(`SELECT JSON_OBJECT('batch',posting_batch_id,'inverse',reversal_posting_batch_id,
      'number',payment_number,'reversed',is_reversed,'reason',reversal_reason,'actor',reversed_by)
      FROM ${key}s WHERE company_id=${cid} AND check_id=${id(record.id)} AND id=${id(record[key + '_id'])}
      AND public_id=${sqlStr(record[key + '_public_id'])} AND ${kind}_id=${id(record[kind + '_id'])}
      AND created_by=${owner} AND money_account_id IS NULL AND payment_method='check'
      AND currency_code='ILS' AND amount=${exact(record.amount)} AND amount_base=amount AND exchange_rate=1
      AND payment_date=${sqlStr(record.received_issued_date)}`)
    must(raw && !raw.includes('\n'))
    return JSON.parse(raw)
  }
  const events = record => sql(`SELECT JSON_OBJECT('id',id,'type',event_type,'from',from_status,'to',to_status,
    'date',event_date,'bank',money_account_id,'ledger',ledger_account_id,'batch',posting_batch_id,
    'inverse',reversal_posting_batch_id,'paymentInverse',payment_reversal_posting_batch_id,
    'settlement',CAST(settlement_base AS CHAR),'fx',CAST(fx_gain_loss_base AS CHAR),'rate',CAST(exchange_rate AS CHAR),
    'notes',notes,'actor',actor_id,'finished',completed_at IS NOT NULL)
    FROM check_events WHERE company_id=${cid} AND check_id=${id(record.id)} ORDER BY id`).split('\n').map(row => JSON.parse(row))
  return { owner, ledger, delta, posting, inverse, payment, events }
}

async function runLocale(browser, session, auditFn, lang, outDir, results, flush) {
  const spec = localeSpecs[lang]
  const output = results.locales[lang]
  const L = spec.labels
  let targets = ['J28']
  let stage = 'init'
  let createdAdvance = null
  let createdTransferPublicId = null
  let createdCheckIn = null
  let createdCheckOut = null
  const created = { advance: null, transfer: null, postedTransfer: null, checkIn: null, checkOut: null }
  let viewedBatch = null

  const step = (keys, label) => {
    targets = keys.split(' ')
    stage = label
  }
  const check = (ok, label, evidence = {}) => {
    for (const key of targets) {
      const row = output[key]
      row.assertions.push({ stage, check: label, ok: !!ok, ...evidence })
      if (!ok) row.status = 'FAIL'
    }
    must(ok)
  }
  const end = (keys, status = 'PASS', reason = null) => {
    for (const key of keys.split(' ')) {
      const row = output[key]
      if (row.status !== 'FAIL' && (row.status !== 'OPEN' || status === 'FAIL')) row.status = status
      if (reason && !row.exceptions.includes(reason)) row.exceptions.push(reason)
    }
  }

  const contextOptions = () => ({
    viewport: desktop,
    deviceScaleFactor: 1,
    locale: spec.browserLocale,
    timezoneId: 'Asia/Hebron',
    colorScheme: 'light',
    reducedMotion: 'reduce',
    serviceWorkers: 'block',
    acceptDownloads: false
  })

  async function withContext(label, keys, fn) {
    step(keys, label)
    const gate = { phase: 'setup', blocked: 0, runtimeErrors: 0, allowSingleSave: false, savedPhases: new Set(), validationSubmit: null }
    let ctx
    let p
    const allowRequest = req => {
      const u = new URL(req.url())
      const verb = req.method()
      if (!local(u)) return false
      if (verb === 'GET' || verb === 'HEAD') return true
      if (verb !== 'POST' || gate.phase === 'viewer') return false
      if (nativePosts.has(u.pathname)) return gate.phase === 'setup'
      if (!wireUpdate.test(u.pathname)) return false
      const allowed = phaseMethods[gate.phase]
      if (!allowed) return false
      let body
      try { body = req.postDataJSON() } catch { return false }
      const calls = (body?.components || []).flatMap(c => c.calls || [])
      const hasSave = calls.some(c => c.method === 'save')
      // Narrowly authorize one malformed save on disposable fixtures to verify real
      // server rejection without relaxing phaseMethods or allowing accidental writes.
      if (hasSave && gate.validationSubmit) {
        const v = gate.validationSubmit
        if (!v.approved || v.sent || gate.blocked || gate.runtimeErrors ||
            gate.phase !== v.phase || here(p) !== v.route ||
            body.components.length !== 1 || calls.length !== 1 ||
            calls[0].method !== 'save' || (calls[0].params || []).length !== 0) return false
        const component = body.components[0]
        let data
        try { data = JSON.parse(component.snapshot).data } catch { return false }
        if (Number(data.pageCompanyId) !== session.companyId) return false
        if (typeof v.validatePayload !== 'function' || !v.validatePayload(data, component.updates || {})) return false
        session.verifyServer()
        v.sent = true
        return true
      }
      if (!calls.every(c => allowed.has(c.method))) return false
      // A settlement permits one UI call on one previously checked record. Consume
      // the allowance synchronously, before waiting for the loading state.
      if (gate.phase === 'j20_confirm' || gate.phase === 'j26_transition') {
        const action = gate.action
        if (!action?.approved || action.sent || gate.blocked || gate.runtimeErrors ||
            body.components.length !== 1 || calls.length !== 1 || calls[0].method !== action.method ||
            JSON.stringify(calls[0].params) !== JSON.stringify(action.params) || here(p) !== action.route) return false
        const component = body.components[0]
        const data = JSON.parse(component.snapshot).data
        if (Number(data.pageCompanyId) !== session.companyId || data.publicId !== action.publicId ||
            (action.status && data.reviewedStatus !== action.status) ||
            Object.keys(component.updates || {}).some(k => !action.fields.includes(k))) return false
        session.verifyServer()
        action.sent = true
        return action
      }
      // Separate one-shot permission for an incomplete draft. Never arm a posting phase.
      if (gate.phase === 'j26_invalid' && calls.some(c => c.method === 'save')) {
        const draft = gate.invalidDraft
        if (!draft || gate.blocked || gate.runtimeErrors || gate.allowSingleSave ||
            here(p) !== draft.route || body.components.length !== 1 || calls.length !== 1 ||
            !same(calls[0].params, [])) return false
        const { snapshot, updates } = body.components[0]
        const { data } = JSON.parse(snapshot)
        if (Number(data.pageCompanyId) !== session.companyId || data[draft.required] !== null ||
            (draft.direction && data.direction !== draft.direction) ||
            !same(Object.keys(updates), [draft.field]) || updates[draft.field] !== draft.value) return false
        session.verifyServer()
        gate.invalidDraft = null
        return true
      }
      if (calls.some(c => c.method === 'save')) {
        if (!gate.allowSingleSave || gate.savedPhases.has(gate.phase) || calls.filter(c => c.method === 'save').length !== 1) return false
        gate.savedPhases.add(gate.phase)
        gate.allowSingleSave = false
      }
      return true
    }
    try {
      session.verifyServer()
      ctx = await browser.newContext(contextOptions())
      await ctx.route('**/*', async route => {
        let ok = false
        try {
          const permission = allowRequest(route.request())
          if (permission && permission !== true) {
            // Hold the single request until the actual submit control is disabled.
            // Exercise a second pointer click only on the cheque paths.
            const point = await permission.button.evaluate(el => {
              const r = el.getBoundingClientRect()
              const x = r.left + r.width / 2, y = r.top + r.height / 2
              return el.disabled && el.contains(document.elementFromPoint(x, y)) ? { x, y } : null
            })
            if (point) {
              if (permission.method === 'recordTransition') await p.mouse.click(point.x, point.y)
              await ready(p)
              permission.protected = await permission.button.isDisabled() && gate.blocked === 0
            }
            ok = permission.protected === true
          } else {
            ok = permission
            // Observe only an already-authorized search. Never synthesize a response.
            if (ok && gate.phase === 'j26_index' && gate.observeSearch && route.request().method() === 'POST' &&
                route.request().postDataJSON().components.some(c => Object.hasOwn(c.updates || {}, 'search'))) {
              const observe = gate.observeSearch
              gate.observeSearch = null
              await observe()
            }
          }
        } catch {}
        if (!ok) gate.blocked++
        await (ok ? route.continue() : route.abort()).catch(() => {})
      })
      await ctx.routeWebSocket('**/*', socket => { gate.blocked++; socket.close() })
      p = await ctx.newPage()
      p.setDefaultTimeout(15000)
      p.setDefaultNavigationTimeout(20000)
      p.on('pageerror', () => { gate.runtimeErrors++ })
      await fn(p, gate)
    } catch (err) {
      const line = Array.from((err.stack || '').matchAll(/funds\.cjs:(\d+):/g), x => Number(x[1])).filter(x => x > 320)[0] || null
      for (const key of targets) {
        output[key].status = 'FAIL'
        output[key].exceptions.push({
          stage,
          line,
          reason: /strict mode violation/i.test(err.message) ? 'ambiguous locator' : err.name === 'TimeoutError' ? 'timeout' : err.name === 'AssertionError' ? 'mismatch' : 'workflow stopped'
        })
      }
      console.log(`WARNING ${lang} ${stage.replace(/\s+/g, '_')} line=${line ?? 0}`)
    } finally {
      if (ctx) await ctx.close().catch(() => {})
      output.runs.push({ name: label, blocked: gate.blocked, runtimeErrors: gate.runtimeErrors })
      flush()
    }
  }

  const here = p => {
    const u = new URL(p.url())
    must(local(u))
    return u.pathname
  }
  const go = async (p, route, status = 200, dest = route.split('?')[0]) => {
    const target = new URL(route, origin)
    must(local(target))
    const res = await p.goto(target.href, { waitUntil: 'domcontentloaded' })
    check(res.status() === status && here(p) === dest, 'Expected destination and HTTP status', { http: res.status() })
    return res
  }
  const localized = async (p, expected = lang) => {
    const ok = await p.evaluate(([l, d]) =>
      document.documentElement.lang === l &&
      document.documentElement.dir === d &&
      getComputedStyle(document.documentElement).direction === d,
    [expected, expected === 'ar' ? 'rtl' : 'ltr'])
    check(ok, 'Page language and computed direction', { locale: expected })
  }
  const ready = async p => {
    await p.waitForFunction(() => !!window.Livewire && !!window.Alpine)
    await p.evaluate(async () => {
      await document.fonts.ready
      await new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)))
    })
  }
  const waitWire = async (p, trigger, method = null) => {
    const [res] = await Promise.all([
      p.waitForResponse(r => {
        if (r.request().method() !== 'POST' || !wireUpdate.test(new URL(r.url()).pathname)) return false
        if (!method) return true
        try {
          const calls = (r.request().postDataJSON()?.components || []).flatMap(c => c.calls || [])
          return calls.some(c => c.method === method)
        } catch { return false }
      }),
      trigger()
    ])
    check(res.status() === 200, 'Livewire update succeeded', { http: res.status() })
    await ready(p)
    return res
  }
  const waitPaymentFormReady = async p => {
    await ready(p)
    await p.waitForFunction(() => {
      const form = document.querySelector('form[data-entry-start]')
      if (!form) return false
      const outer = form.querySelector(':scope > fieldset')
      const submit = form.querySelector('button[type="submit"]')
      return (!outer || !outer.disabled) && submit && !submit.disabled
    })
  }
  const postNative = async (p, selector, endpoint, dest, status = 302) => {
    const button = p.locator(selector)
    await button.waitFor()
    const [response] = await Promise.all([
      p.waitForResponse(r => r.request().method() === 'POST' && new URL(r.url()).pathname === endpoint),
      p.waitForEvent('domcontentloaded'),
      button.click()
    ])
    check(response.status() === status && here(p) === dest, 'Native submit and destination', { http: response.status() })
  }
  const ensureLocale = async p => {
    if (await p.locator('html').getAttribute('lang') !== lang) {
      await postNative(p, `form[action$="/locale"]:has(input[value="${lang}"]) button[type="submit"]`, '/locale', here(p))
    }
    await localized(p)
  }
  const login = async (p, gate, email = session.user.email, secret = session.user.password, dest = '/dashboard') => {
    gate.phase = 'setup'
    await go(p, '/login')
    await ensureLocale(p)
    await ready(p)
    await p.locator('#email').fill(email)
    await p.locator('#password').fill(secret)
    await postNative(p, 'form:has(#email) button[type="submit"]', '/login', dest)
    await localized(p)
  }
  const errorShell = async (p, status, forbiddenTokens = []) => {
    await localized(p)
    const bodyText = await p.locator('body').innerText()
    const hasLeak = pageLeakScan.test(bodyText) || forbiddenTokens.some(t => t && bodyText.includes(t))
    check(
      (await p.locator('#error-title').innerText()).trim() === errHeading[status][spec.ix] &&
      (await p.locator('main .status bdi').innerText()).trim() === String(status) &&
      await p.locator('main a[href="/"]').count() === 1 &&
      !hasLeak &&
      !await p.locator('form,aside,script,pre,[data-report-problem-trigger]').count(),
      'Localized safe error shell without leaked data',
      { http: status }
    )
  }
  const errorShellViewports = async (p, status, forbiddenTokens, name) => {
    for (const size of sizes) {
      await p.setViewportSize(size)
      await p.evaluate(() => new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r))))
      await errorShell(p, status, forbiddenTokens)
      const metrics = await p.evaluate(() => {
        const home = document.querySelector('main a[href="/"]')
        const r = home ? home.getBoundingClientRect() : null
        const x = r ? r.left + r.width / 2 : 0
        const visible = Boolean(r && r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight &&
          [r.top + 2, r.top + r.height / 2, r.bottom - 2].every(y => home.contains(document.elementFromPoint(x, y))))
        return {
          width: innerWidth,
          height: innerHeight,
          overflow: Math.max(0, document.documentElement.scrollWidth - innerWidth),
          dir: getComputedStyle(document.documentElement).direction,
          homeHeight: r ? Math.floor(r.height) : 0,
          homeWidth: r ? Math.floor(r.width) : 0,
          homeVisible: visible
        }
      })
      const min = size.width < 1024 ? 44 : 36
      check(metrics.overflow === 0 && metrics.homeVisible && metrics.homeHeight >= min && metrics.homeWidth >= min,
        'Denied error shell fits viewport with reachable home action', { name, http: status, width: size.width, ...metrics })
      const file = `${name}__${lang}__${size.width}x${size.height}.png`
      await p.screenshot({
        path: path.join(outDir, file),
        animations: 'disabled',
        fullPage: false,
        mask: [p.locator('.ref-box code')],
        caret: 'hide'
      })
      for (const key of targets) output[key].screenshots.push(file)
      output.frames[file] = {
        region: 'viewport',
        width: size.width,
        height: size.height,
        overflow: metrics.overflow,
        minActionHeight: metrics.homeHeight,
        dir: metrics.dir
      }
    }
    await p.setViewportSize(desktop)
  }
  const fieldVal = (data, updates, key) => {
    if (Object.hasOwn(updates, key)) return updates[key]
    if (!key.includes('.')) return data[key]
    const dot = key.indexOf('.')
    const raw = data[key.slice(0, dot)]
    const map = Array.isArray(raw) ? raw[0] : raw
    return map && typeof map === 'object' ? map[key.slice(dot + 1)] : undefined
  }
  const exactEq = (val, expected) => {
    const s = String(val ?? '')
    return /^-?\d+(?:\.\d+)?$/.test(s) && exact(s) === exact(expected)
  }
  const capture = async (p, name, viewports = sizes, focusedViewport = false) => {
    await localized(p)
    if (targets.includes('W097')) {
      check(/^\/money\/checks\/create\/(incoming|outgoing)$/.test(here(p)), 'Cheque entry evidence comes from the create route')
    }
    if (targets.includes('W098')) {
      check(/^\/money\/checks\/[0-9A-HJKMNP-TV-Z]{26}$/.test(here(p)), 'Cheque detail evidence comes from the show route')
    }
    for (const size of viewports) {
      await p.setViewportSize(size)
      await p.evaluate(async () => {
        await document.fonts.ready
        await new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)))
      })
      const safety = await p.evaluate(leakSource => {
        const leakRe = new RegExp(leakSource, 'i')
        const main = document.querySelector('main#app-main')
        const text = main ? main.innerText : ''
        return {
          safeText: main && !leakRe.test(text),
          noForbiddenNode: !document.querySelector('main#app-main :is(canvas,iframe,#account-options)') &&
            !document.querySelector('#account-options')?.getClientRects().length
        }
      }, pageLeakScan.source)
      check(safety.safeText && safety.noForbiddenNode, 'Screenshot DOM passed safety filter', { scene: name, width: size.width })
      const metrics = await p.evaluate(auditFn)
      const controlMeasurements = await p.evaluate(() => [...document.querySelectorAll('main details > summary, main .data-table a[data-row-link].touch-action')]
        .filter(el => el.getClientRects().length)
        .map(el => ({kind:el.tagName, height:el.getBoundingClientRect().height, width:el.getBoundingClientRect().width})))
      for (const box of controlMeasurements) {
        if (box.kind === 'A' || name.match(/check.*detail/)) {
          check(box.height >= (size.width < 1024 ? 44 : 36), 'Measured action meets the minimum height', {name,width:size.width,box})
        }
      }
      if (name.includes('salary-blocked')) {
        const labels=await p.locator('.dialog-shell[role=dialog]:visible dl dd').allTextContents()
        check(labels.filter(s => /SAL-\d+-\d+/.test(s)).length===1, 'Salary number appears only once in the blocked review')
        check(labels.some(s => /ADV-\d+-\d+/.test(s)) && labels.some(s => /SLP-\d+-\d+/.test(s)), 'Salary review retained the separate advance and payment')
      }
      const minActionHeight = await p.evaluate(() => {
        const nodes = [...document.querySelectorAll('form[data-entry-form] button[type="submit"], main a.touch-action, main button.min-h-11, [role="dialog"] button')]
          .filter(e => e.getClientRects().length)
        return nodes.length ? Math.min(...nodes.map(e => Math.floor(e.getBoundingClientRect().height))) : 999
      })
      const fieldProblems = metrics.fields.filter(f => f.problems.length).length
      const file = `${name}__${lang}__${size.width}x${size.height}.png`
      const modal = name.startsWith('j20-')
      await (modal || focusedViewport ? p : p.locator('main#app-main')).screenshot({
        path: path.join(outDir, file),
        animations: 'disabled',
        ...(focusedViewport ? { fullPage: false, mask: [p.locator('[aria-controls="account-options"] :text-matches("@")')] } : {}),
        caret: 'hide'
      })
      for (const key of targets) output[key].screenshots.push(file)
      output.frames[file] = {
        region: modal || focusedViewport ? 'viewport' : 'main#app-main',
        width: size.width,
        height: size.height,
        overflow: metrics.overflow,
        fieldCount: metrics.fields.length,
        fieldProblems,
        controlMeasurements, minActionHeight: minActionHeight === 999 ? null : minActionHeight,
        dir: metrics.dir
      }
      if (metrics.overflow > 0) {
        output.frames[file].overflowWarning = true
        for (const key of targets) output[key].exceptions.push(`Horizontal overflow in ${file}: ${metrics.overflow}px`)
      }
      if (size.width < 768 && minActionHeight < 44) {
        output.frames[file].touchWarning = true
        for (const key of targets) output[key].exceptions.push(`Mobile target below 44px in ${file}: ${minActionHeight}px`)
      }
      console.log(`GEOMETRY ${file} overflow=${metrics.overflow} fieldProblems=${fieldProblems} minAction=${minActionHeight === 999 ? 'na' : minActionHeight}`)
    }
    if (!focusedViewport) await p.setViewportSize(desktop)
  }

  // Observe actual control geometry inside the viewport, including fixed chrome.
  // For server validation, measure the application's own focus and scroll first.
  const verifyActionBar = async (p, submit, name) => {
    if (p.viewportSize().width !== mobile.width) return
    await ready(p)
    const pos = await submit.evaluate(async el => {
      const origin = window.scrollY
      const sample = async y => {
        window.scrollTo({ top: y, behavior: 'instant' })
        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))
        const b = el.getBoundingClientRect()
        const visible = b.top >= 0 && b.bottom <= innerHeight &&
          [b.left + 2, b.left + b.width/2, b.right - 2].every(x =>
            [b.top + b.height/2, b.top + 8, b.bottom - 8].every(y => el.contains(document.elementFromPoint(x, y))))
        return { scroll: window.scrollY, sticky: getComputedStyle(el.closest('[data-mobile-actions]')).position === 'sticky', visible }
      }
      const first = await sample(0)
      const middle = await sample((document.documentElement.scrollHeight - innerHeight) / 2)
      const last = await sample(document.documentElement.scrollHeight)
      window.scrollTo({ top: origin, behavior: 'instant' })
      return [first, middle, last]
    })
    check(pos.every(x => x.sticky && x.visible), 'Full primary control available from top to bottom before keyboard traversal', { name, pos })
    await ready(p)
  }

  const focusedControl = async (p, control, name, { automatic = false, summaryFocus = false, frame = false, paymentLink = false, keyboardOnly = false } = {}) => {
    await control.waitFor({ state: 'visible' })
    if (paymentLink) {
      // The linked receipt/payment is the next keyboard stop after Back.
      await p.locator('main a[href*="/money/checks#money-"]').focus()
      await p.keyboard.press('Tab')
    } else if (automatic) {
      if (summaryFocus) {
        await p.waitForFunction(() => document.activeElement?.matches('[data-form-attention][role="alert"]'))
      } else {
        await p.waitForFunction(() => document.activeElement?.getAttribute('aria-invalid') === 'true')
      }
    } else if (!keyboardOnly) {
      await p.keyboard.press('Shift')
      await control.focus()
      await control.evaluate(el => el.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'instant' }))
    }
    await ready(p)
    const box = await control.evaluate(el => {
      const r = el.getBoundingClientRect()
      const x = r.left + r.width / 2
      const visible = [r.top + 2, r.top + r.height / 2, r.bottom - 2].every(y => el.contains(document.elementFromPoint(x, y)))
      return {
        width: innerWidth, height: innerHeight, targetHeight: r.height, targetWidth: r.width, top: r.top, bottom: r.bottom,
        focus: document.activeElement === el, keyboardFocus: el.matches(':focus-visible'),
        visible: visible && r.left >= 0 && r.right <= innerWidth &&
          r.top >= 0 && r.bottom <= innerHeight && el.scrollWidth <= el.clientWidth + 1,
        scrollY: window.scrollY
      }
    })
    const min = box.width === mobile.width ? 44 : 36
    check(box.focus && box.visible && box.targetHeight >= min && box.targetWidth >= min && (!keyboardOnly || box.keyboardFocus) &&
      (!paymentLink || (box.keyboardFocus && (box.width !== desktop.width || box.targetHeight === 36))),
    'Focused control is fully visible and meets target size', { control: name, automatic, ...box })
    if (frame) await capture(p, name, [p.viewportSize()], true)
  }

  const expectConfirm = async (p, actionFn, accept, expectedFragment, onDialogAfter = null) => {
    let seen = null
    p.once('dialog', async d => {
      seen = { type: d.type(), message: d.message() }
      if (accept) await d.accept()
      else await d.dismiss()
      if (onDialogAfter) onDialogAfter()
    })
    await actionFn()
    await p.waitForFunction(() => true)
    check(seen && seen.type === 'confirm' && seen.message.includes(expectedFragment), 'Expected localized confirm prompt', { accepted: accept })
  }

  const openAndCancelReversal = async (p, triggerSelector, expectedTokens, screenshotName = null, expectBlocked = false, table = null, recordId = null, byPublicId = false) => {
    const statusBefore = table ? session.recordStatus(table, recordId, byPublicId) : null
    const countsBefore = session.counts()
    await waitWire(p, () => p.locator(triggerSelector).click(), 'openReversalReview')
    const dialog = p.locator('.dialog-shell[role="dialog"][aria-modal="true"]:visible')
    await dialog.waitFor()
    check(await p.locator('[role=dialog][aria-modal=true]:visible').count() === 1, 'Only one active modal is visible')
    const dlgText = await dialog.innerText()
    check(dlgText.includes(L.reviewTitle), 'Standalone reversal review dialog opened')
    // Compare the original and its inverse directly to the scoped synthetic row, including currencies.
    const paired = await dialog.locator('dl').first().evaluate(dl => Object.fromEntries(
      [...dl.querySelectorAll('dt')].map(dt => [dt.innerText.trim(),dt.nextElementSibling.innerText.trim()])
    ))
    const labels = lang === 'ar'
      ? ['المبلغ الأصلي','يزيد رصيد الحساب بمقدار','ينقص رصيد الحساب بمقدار','صافي الراتب الأصلي','ينقص الراتب المستحق بمقدار','المبلغ المُرسل أصلاً','يرجع إلى المصدر','المبلغ المُستلم أصلاً','يُسحب من الوجهة']
      : ['Original amount','Account increases by','Account decreases by','Original net salary','Salary due decreases by','Originally sent','Returned to source','Originally received','Removed from destination']
    const movements = table === 'money_transfers'
      ? [['from_amount','from_currency_code',5,6],['to_amount','to_currency_code',7,8]]
      : table === 'salary_entries' ? [['net_payable','currency_code',3,4]]
      : [['amount','currency_code',0,table === 'customer_payments' ? 2 : 1]]
    for (const [amount,currency,original,effect] of movements) {
      const by = byPublicId ? 'public_id' : 'id'
      const economic = session.sql(`SELECT CONCAT(FORMAT(${amount},2,'en_US'),' ',${currency}) FROM ${table} WHERE company_id=${session.companyId} AND ${by}=${sqlStr(recordId)}`)
      check(paired[labels[original]] === economic, 'Original movement agrees with stored amount and currency', {table,amount})
      check(expectBlocked ? !(labels[effect] in paired) : paired[labels[effect]] === economic,
        'Inverse shows the appropriate direction and currency only for available actions', {table,amount,expectBlocked})
    }
    for (const token of expectedTokens) {
      check(dlgText.includes(token), 'Reversal review displays expected detail', { hasToken: true })
    }
    if (table === 'salary_entries' || table === 'salary_payments') {
      const allocation = lang === 'ar' ? 'المبلغ المُسوّى' : 'Amount applied'
      const allocationStatus = lang === 'ar' ? 'حالة التسوية' : 'Allocation status'
      const allocations = await dialog.locator('dl').evaluateAll((lists, {allocation,allocationStatus}) => lists.flatMap(dl => {
        const cells = [...dl.querySelectorAll('dt')].map(dt => [dt.textContent.trim(),dt.nextElementSibling.textContent.trim()])
        const value = Object.fromEntries(cells)
        return value[allocation] ? [{number: cells[0][1], amount: value[allocation], status: value[allocationStatus]}] : []
      }), {allocation,allocationStatus})
      const salary = table === 'salary_entries'
      const doc = salary ? session.fx.payroll_salary_payment.payment_number : session.fx.payroll_salary_entry.salary_number
      const active = lang === 'ar' ? 'فعّال' : 'Active'
      check(allocations.length === (salary ? 2 : 1) &&
        allocations.some(o => o.number === doc && o.amount === '2,700.00 ILS' && o.status === active) &&
        (!salary || allocations.some(o => o.number.startsWith('ADV-') && o.amount === '300.00 ILS' && o.status === active)),
        'Each linked payroll document has its own exact allocation, currency and status')
    }
    if (expectBlocked) {
      check(
        dlgText.includes(table === 'salary_entries' ? L.salaryBlocked : L.reviewBlocked) &&
        await dialog.locator('button[type="submit"]').count() === 0,
        'Blocked reversal shows alert and hides confirm button'
      )
    } else {
      check(
        await dialog.locator('#review-reason').isVisible() &&
        await dialog.locator('button.bg-danger[type="submit"]').isVisible() &&
        await dialog.locator('button[type="submit"]').innerText().then(t => t.includes(L.confirmReversalBtn)),
        'Allowed reversal shows consequence, reason input and confirm button'
      )
    }
    const dismiss = dialog.getByRole('button', {name: expectBlocked ? spec.closeLabel : (lang === 'ar' ? 'إلغاء' : 'Cancel'), exact:true}).and(dialog.locator('button:not([aria-label])'))
    if (screenshotName?.startsWith('j20-')) {
      check(!/(?:Record #|السجل #|\bposted\b|Invoice ID|رقم الفاتورة الداخلي)/.test(dlgText),'Reversal presentation uses customer document numbers and localized status')
      check(await dismiss.count() === 1 && await dismiss.isVisible(), 'Review has an inline close or cancel matching its state')
    }
    if (screenshotName) await capture(p, screenshotName, sizes)
    await waitWire(p, () => screenshotName !== 'j20-expense-review' ? dismiss.click() : dialog.locator(`button[aria-label="${spec.closeLabel}"]`).click(), 'closeReversalReview')
    await dialog.waitFor({state:'hidden'})
    check(await dialog.count() === 0, 'Reversal review dialog closed cleanly')
    check(JSON.stringify(session.counts()) === JSON.stringify(countsBefore), 'Cancelling reversal review made zero DB writes')
    if (table) {
      check(session.recordStatus(table, recordId, byPublicId) === statusBefore, 'Posted record status unchanged after cancellation')
    }
  }

  const employeeMeta = session.hasFundsFixtures ? session.fx.funds_qa[spec.employeeKey] : session.fx.employee
  const cashIlsId = session.accountIdByTypeCurrency('cash', 'ILS')
  const bankIlsId = session.accountIdByTypeCurrency('bank', 'ILS')
  const bankUsdId = session.hasFundsFixtures ? String(session.fx.funds_qa.bank_usd.id) : null
  const customerId = session.partyId('customers', session.fx.customer.public_id)
  const vendorId = session.partyId('vendors', session.fx.vendor.public_id)

  async function settle(p, gate) {
    const { transfer, checkIn, checkOut } = created
    const reviewButton = 'button[wire\\:click="openReversalReview"]'
    const transition = type => p.locator(`main button[wire\\:click="recordTransition('${type}')"]`)
    const summary = p.locator('main [data-entry-form] details > summary')
    const status = p.locator('main [role="status"] bdi')
    const note = p.locator('#money-notes')
    const eventDate = p.locator('#money-eventDate')
    const open = async route => {
      gate.phase = 'denied'
      await go(p, route)
      await ready(p)
      await localized(p)
    }
    const size = async viewport => {
      await p.setViewportSize(viewport)
      await ready(p)
    }
    const sourceRoute = record => record.direction === 'incoming'
      ? '/payments/' + record.customer_payment_public_id
      : '/vendor-payments/' + record.vendor_payment_public_id
    const sourceLink = record => p.locator(`main dl a[href$="${sourceRoute(record)}"]`)
    const protectedRows = () => [
      session.recordStatus('customer_payments', session.fx.customer_payment.public_id, true),
      session.recordStatus('vendor_payments', session.fx.vendor_payment.public_id, true),
      session.recordStatus('money_transfers', session.fx.transfer.public_id, true),
      session.recordStatus('expenses', session.fx.expense.public_id, true),
      session.recordStatus('employee_advances', created.advance.id),
      session.recordStatus('salary_entries', session.fx.payroll_salary_entry.id),
      session.recordStatus('salary_payments', session.fx.payroll_salary_payment.id)
    ]
    check(session.hasFundsFixtures && output.runs.length === 9 && output.runs.every(r => !r.blocked && !r.runtimeErrors) &&
      viewedBatch && created.postedTransfer?.public_id === transfer &&
      ids.every(k => output[k].status !== 'FAIL') && created.advance && ulid.test(transfer) &&
      transfer !== session.fx.transfer.public_id && ulid.test(checkIn?.public_id) && ulid.test(checkOut?.public_id) &&
      ulid.test(checkIn.customer_payment_public_id) && ulid.test(checkOut.vendor_payment_public_id) &&
      checkIn.customer_payment_public_id !== session.fx.customer_payment.public_id &&
      checkOut.vendor_payment_public_id !== session.fx.vendor_payment.public_id,
    'All cancellation and permission contexts completed cleanly with distinct run-created records')
    const untouched = protectedRows()
    const db = settlementEvidence(session, check, cashIlsId, bankIlsId)
    const tr = session.transferRecord(transfer)
    check(String(tr.created_by) === db.owner && tr.notes === spec.transferNote && !Number(tr.is_reversed) &&
      tr.reversal_posting_batch_id === null && String(tr.from_money_account_id) === cashIlsId &&
      String(tr.to_money_account_id) === bankIlsId && tr.from_currency_code === 'ILS' && tr.to_currency_code === 'ILS' &&
      exact(tr.from_amount) === exact(spec.transferAmount) && exact(tr.to_amount) === exact(spec.transferAmount),
    'Only the owner transfer created for this locale is eligible for reversal')
    const trBatch = db.posting(tr.posting_batch_id, 'money_transfer', tr.id, tr.transfer_date, spec.transferAmount, 'bank', 'cash')
    check(same(tr, created.postedTransfer) && same(trBatch, viewedBatch),
      'The owner is reversing exactly the posted transfer and journal inspected by the Viewer')
    const initial = session.counts()
    await login(p, gate)
    const attempts = new Set()

    // No retries or direct Livewire invocations. Each validation and each business
    // action is separately armed only after checking its visible consequences.
    const submit = async (record, button, type, prior, attempt) => {
      const isTransfer = type === 'reverse'
      const method = isTransfer ? 'confirmReversalReview' : 'recordTransition'
      const route = (isTransfer ? '/money/transfers/' : '/money/checks/') + record.public_id
      check(!attempts.has(attempt) && here(p) === route && await button.isEnabled() && !gate.action &&
        gate.blocked === 0 && gate.runtimeErrors === 0, 'One enabled, reviewed action on the expected detail', { attempt })
      attempts.add(attempt)
      if (isTransfer) {
        await focusedControl(p, button, 'j45-keyboard-confirm', { keyboardOnly: true, frame: true })
        check(await button.evaluate(el => document.activeElement === el && el.matches(':focus-visible')),
          'Keyboard focus remains on the reviewed confirmation before Enter')
      } else {
        await focusedControl(p, button, 'j26-' + attempt)
      }
      let prompts = 0
      const action = {
        method, route, button, publicId: record.public_id, status: prior, params: isTransfer ? [] : [type],
        fields: isTransfer ? ['reason'] : ['eventDate', 'bankId', 'notes', 'rate'],
        approved: isTransfer, sent: false, protected: false
      }
      const onDialog = async dialog => {
        prompts++
        action.approved = !isTransfer && prompts === 1 && dialog.type() === 'confirm' && dialog.message() === L.prompt[type]
        await (action.approved ? dialog.accept() : dialog.dismiss())
      }
      gate.action = action
      gate.phase = isTransfer ? 'j20_confirm' : 'j26_transition'
      p.on('dialog', onDialog)
      try {
        await waitWire(p, () => isTransfer ? p.keyboard.press('Enter') : button.click(), method)
        check(action.approved && action.sent && action.protected && prompts === (isTransfer ? 0 : 1) &&
          !gate.blocked && !gate.runtimeErrors, isTransfer
          ? 'Enter submitted the reviewed reversal once and confirmation was disabled in flight'
          : 'Confirmed once, second pointer click disabled in flight, no duplicate request', { attempt })
      } finally {
        p.off('dialog', onDialog)
        gate.phase = 'denied'
        gate.action = null
      }
    }

    const movement = async (account, route, pairs) => {
      await open('/money/accounts/' + session.fx.funds_qa[account + '_ils'].public_id)
      const rows = p.locator('main .money-list-row').filter({ has: p.locator(`a[href$="${route}"]`) })
      check(await rows.count() === pairs.length, 'Account shows only the expected movements linked to this source', { account, count: pairs.length })
      for (const [batch, incoming] of pairs) {
        const line = incoming ? batch.debitLine : batch.creditLine
        const row = p.locator(`main [wire\\:key="account-movement-${line}"]`)
        const end = row.locator('.merchant-row-end')
        check(await row.locator(`a[href$="${route}"]`).count() === 1 &&
          await row.getByText(batch.date, { exact: true }).count() === 1 &&
          await end.getByText(incoming ? L.moneyIn : L.moneyOut, { exact: true }).count() === 1 &&
          clean(await end.locator('bdi[dir="ltr"]').first().innerText()) === batch.amount + ' ILS',
        'Account history shows exact date, source, direction and amount for the posting line',
        { account, incoming, amount: batch.amount, currency: 'ILS' })
      }
    }
    const register = async (kind, record, label, number) => {
      const route = '/money/' + kind
      const hash = '#money-' + record.public_id
      const back = p.locator(`main a[href$="${route}${hash}"]`)
      await Promise.all([p.waitForURL(u => local(u) && u.pathname === route && u.hash === hash), back.click()])
      await ready(p)
      const row = p.locator('main ' + hash)
      check(await row.count() === 1 && await row.getByText(label, { exact: true }).count() === 1 &&
        await row.getByText(number, { exact: true }).count() === 1, 'Back returns to the original register row and its terminal status')
      const link = row.locator(`a[href*="${route}/${record.public_id}"]`)
      await Promise.all([p.waitForURL(u => local(u) && u.pathname === route + '/' + record.public_id), link.click()])
      await ready(p)
      await localized(p)
    }

    step('J45 J20 J26 W095', 'Owner reaches and confirms the reviewed transfer reversal by keyboard')
    const transferRoute = '/money/transfers/' + transfer
    await open(transferRoute)
    const trigger = p.locator(reviewButton)
    check(clean(await status.innerText()) === L.postedMoney &&
      clean(await p.locator('main h1 bdi').innerText()) === tr.transfer_number &&
      clean(await trigger.innerText()) === L.reverseTransfer && await trigger.isEnabled(),
    'Owner sees the same posted transfer with an enabled localized reversal action')

    // Count trusted keys without retaining text. Observe pointer input through
    // the completed reversal, including the time the request is held in flight.
    const trace = await p.evaluateHandle(() => {
      const counts = { tabs: 0, openEnter: 0, reasonKeys: 0, confirmEnter: 0, pointerDown: 0 }
      const listener = new AbortController()
      const options = { capture: true, passive: true, signal: listener.signal }
      document.addEventListener('pointerdown', () => { counts.pointerDown++ }, options)
      document.addEventListener('keydown', e => {
        if (!e.isTrusted) return
        if (e.key === 'Tab') counts.tabs++
        if (e.target.id === 'review-reason' && e.key.length === 1) counts.reasonKeys++
        if (e.key !== 'Enter') return
        if (e.target.getAttribute('wire:click') === 'openReversalReview') counts.openEnter++
        if (e.target.type === 'submit' && e.target.form?.getAttribute('wire:submit') === 'confirmReversalReview') counts.confirmEnter++
      }, options)
      return () => { listener.abort(); return counts }
    })
    const tabTo = async (control, name, modal = null) => {
      await control.waitFor()
      let tabs = 0
      const focused = () => control.evaluate(el => document.activeElement === el)
      while (!await focused() && tabs < (modal ? 8 : 120)) {
        await p.keyboard.press('Tab')
        tabs++
        if (modal && !await modal.evaluate(el => el.contains(document.activeElement))) break
      }
      check(await focused() && here(p) === transferRoute && (!modal || await modal.evaluate(el => el.contains(document.activeElement))),
        'Keyboard reached the expected control without leaving the page or active dialog', { control: name, tabs })
    }
    await tabTo(trigger, 'review')
    await focusedControl(p, trigger, 'j45-keyboard-review', { keyboardOnly: true, frame: true })
    gate.phase = 'j26_transfer_review'
    await waitWire(p, () => p.keyboard.press('Enter'), 'openReversalReview')
    const dialog = p.locator('.dialog-shell[role="dialog"][aria-modal="true"]:visible')
    await dialog.waitFor()
    await p.waitForFunction(() => document.activeElement?.closest('.dialog-shell[role="dialog"][aria-modal="true"]'))
    check(await dialog.evaluate(el => el.contains(document.activeElement)), 'Opening by Enter moved focus into the review dialog')
    const review = clean(await dialog.innerText())
    const confirm = dialog.locator('button.bg-danger[type="submit"]')
    check(await dialog.count() === 1 && [L.reviewTitle, L.effectTransfer, tr.transfer_number, spec.bankIlsLabel, spec.cashLabel]
      .every(token => review.includes(token)) && review.split(spec.transferAmount + ' ILS').length === 5 &&
      clean(await confirm.innerText()) === L.confirmReversalBtn, 'Fresh review shows both original and inverse ILS legs before approval')
    const reason = 'Synthetic J20 ' + lang + ' transfer correction'
    const reasonInput = dialog.locator('#review-reason')
    await tabTo(reasonInput, 'reason', dialog)
    await focusedControl(p, reasonInput, 'j45-keyboard-reason', { keyboardOnly: true })
    await p.keyboard.type(reason)
    await tabTo(confirm, 'confirm', dialog)
    check(await reasonInput.inputValue() === reason && !gate.blocked && !gate.runtimeErrors,
      'Typed reason is intact at the keyboard confirmation step')
    db.delta(initial)
    await submit(tr, confirm, 'reverse', null, 'transfer-reversal')
    await dialog.waitFor({ state: 'hidden' })
    await status.filter({ hasText: L.status.reversed }).waitFor()
    const keys = await trace.evaluate(stop => stop())
    await trace.dispose()
    check(keys.tabs > 0 && keys.openEnter === 1 && keys.reasonKeys === reason.length &&
      keys.confirmEnter === 1 && keys.pointerDown === 0,
    'Keyboard-only reversal from posted detail through successful confirmation', keys)
    db.delta(initial, { posting_batches: 1, posting_lines: 2 })
    const reversed = session.transferRecord(transfer)
    check(Number(reversed.is_reversed) === 1 && String(reversed.reversed_by) === db.owner && reversed.reversal_reason === reason &&
      isoDate.test(reversed.reversal_date) && reversed.reversal_date >= tr.transfer_date &&
      same(reversed, { ...tr, is_reversed: reversed.is_reversed, reversal_date: reversed.reversal_date, reversal_reason: reason,
        reversed_by: reversed.reversed_by, reversal_posting_batch_id: reversed.reversal_posting_batch_id }),
    'Reversal retained both original transfer legs and recorded the owner, reason and date')
    const trInverse = db.inverse(trBatch, reversed.reversal_posting_batch_id, reversed.reversal_date)
    const checkTransfer = async () => {
      const main = clean(await p.locator('main').innerText())
      check(clean(await status.innerText()) === L.status.reversed && main.includes(L.reversalDate + ' ' + reversed.reversal_date) &&
        main.includes(tr.transfer_number) && main.includes(spec.transferNote) && main.includes(reason) && !await p.locator(reviewButton).count() &&
        !await p.locator('form[wire\\:submit="confirmReversalReview"]').count(),
      'Reversed transfer shows its date and retains history without a second reversal control')
    }
    await checkTransfer()
    await focusedControl(p, p.locator(`main a[href$="#money-${transfer}"]`), 'j20-reversed-transfer', { frame: true })
    await size(mobile)
    await checkTransfer()
    await focusedControl(p, p.locator(`main a[href$="#money-${transfer}"]`), 'j20-reversed-transfer', { frame: true })
    await size(desktop)
    step('J45 J20 J26 W093 W095', 'Reversed transfer survives register navigation and reload')
    await register('transfers', tr, L.status.reversed, tr.transfer_number)
    await checkTransfer()
    await movement('cash', transferRoute, [[trBatch, false], [trInverse, true]])
    await movement('bank', transferRoute, [[trBatch, true], [trInverse, false]])
    db.delta(initial, { posting_batches: 1, posting_lines: 2 })

    for (const record of [checkIn, checkOut]) {
      const incoming = record === checkIn
      const direction = incoming ? 'incoming' : 'outgoing'
      const start = incoming ? 'received' : 'issued'
      const amount = incoming ? spec.checkInAmount : spec.checkOutAmount
      const route = '/money/checks/' + record.public_id
      const source = incoming ? 'customer_payment' : 'vendor_payment'
      const account = p.locator('#deposit-bank')
      const link = sourceLink(record)
      const linkLabel = incoming ? L.customerReceipt : L.vendorPayment
      step('J20 J26 W098', 'Verify ' + direction + ' cheque identity and reachable controls')
      check(record.direction === direction && record.status === start && Number(record.event_count) === 1 &&
        String(record.created_by) === db.owner && record.currency_code === 'ILS' && exact(record.amount) === exact(amount) &&
        record.check_number === (incoming ? spec.checkInNumber : spec.checkOutNumber) &&
        record.notes === (incoming ? spec.checkInNotes : spec.checkOutNotes) &&
        (incoming ? String(record.customer_id) === customerId && record.drawn_money_account_id === null :
          String(record.vendor_id) === vendorId && String(record.drawn_money_account_id) === bankIlsId) &&
        same(session.checkRecord(record.public_id), record), 'Run-created cheque is unchanged since its dismissed review')
      const original = db.payment(record)
      const originalBatch = db.posting(original.batch, source, record[source + '_id'], record.received_issued_date, amount,
        incoming ? 'checks_in_hand' : 'accounts_payable', incoming ? 'accounts_receivable' : 'checks_issued')
      let history = db.events(record)
      check(!Number(original.reversed) && original.inverse === null && history.length === 1 && history[0].type === start &&
        history[0].from === null && history[0].to === start && history[0].date === record.received_issued_date &&
        String(history[0].actor) === db.owner && Number(history[0].finished) === 1,
      'One completed initial event links to the correct unreversed cheque payment')
      let clearance, clearanceInverse
      const persisted = (state, payment = original) => {
        const actual = session.checkRecord(record.public_id)
        const expected = { ...record, status: state }
        check(/^[0-9]+$/.test(String(actual.event_count)) && String(actual.event_count) === String(history.length),
          'Exact persisted event count matches ledger history', { state, events: history.length, representation: typeof actual.event_count })
        expected.event_count = actual.event_count
        check(same(actual,expected),'Cheque metadata and payment linkage match after the action',
          {state, differentKeys:Object.keys(expected).filter(k => !same(expected[k],actual[k]))})
        check(same(db.events(record),history),'Ordered event history matches after the action',{state})
        check(same(db.payment(record),payment),'Payment state matches the action',{state})
      }
      const detail = async state => {
        await status.filter({ hasText: L.status[state] }).waitFor()
        const lines = await p.locator('main section ol > li').evaluateAll(rows => rows.map(row =>
          [...row.querySelectorAll('bdi')].slice(0, 2).map(b => b.innerText.trim())))
        const main = clean(await p.locator('main').innerText())
        check(clean(await status.innerText()) === L.status[state] && clean(await link.innerText()) === linkLabel &&
          [record.check_number, record.due_date, amount + ' ILS', record.bank_name, record.drawer, record.notes].every(t => main.includes(t)) &&
          same(lines, history.map(e => [L.status[e.to], e.date])),
        'Localized status, instrument, source and chronological history agree with persisted events', { state })
        const available = {
          received: ['deposit', 'return', 'cancel'], issued: ['clear', 'return', 'cancel'],
          deposited: ['clear', 'return', 'cancel'], cleared: ['return'], returned: [], cancelled: []
        }[state]
        const actual = await p.locator('main button[wire\\:click^="recordTransition"]').evaluateAll(nodes =>
          nodes.map(n => n.getAttribute('wire:click')))
        check(same(actual, available.map(type => `recordTransition('${type}')`)) &&
          await eventDate.count() === Number(available.length > 0) && await account.count() === Number(state === 'received') &&
          !await p.locator('main #money-rate, main [data-form-attention], main [aria-invalid=true]').count() &&
          (!incoming || state === 'received' || main.includes(spec.bankIlsLabel)),
        'Only valid next actions remain, with the recorded bank and no obsolete errors or FX inputs', { state })
      }
      const followSource = async reversed => {
        await Promise.all([p.waitForURL(u => local(u) && u.pathname === sourceRoute(record)), link.click()])
        await ready(p)
        await localized(p)
        const cards = p.locator('main .document-summary-card')
        const amounts = (await cards.locator('bdi[dir="ltr"]').allTextContents()).slice(0, 3).map(clean)
        check(clean(await p.locator('main h1').innerText()) === original.number &&
          (await p.locator('main').innerText()).includes(record.check_number) &&
          !await p.locator(reviewButton).count() && same(amounts, [amount, '0.00', reversed ? '0.00' : amount]),
        'Cheque link opens the matching payment, prevents standalone reversal and shows the correct available credit', { reversed })
        if (reversed) {
          check(clean(await p.locator('main h1 + span').innerText()) === (incoming ? L.status.reversed : L.reversedVendor) &&
            (await cards.first().innerText()).includes(L.originalAmount) &&
            !await p.locator('main button[wire\\:click="openCreditForm"], main form[wire\\:submit="applyCredit"]').count(),
          'Linked payment is visibly reversed with its original amount retained and no reusable credit')
        }
      }

      step('J20 J26 W097', 'Reach the ' + direction + ' form summary by keyboard')
      await open('/money/checks/create/' + direction)
      for (const viewport of sizes) {
        await size(viewport)
        await focusedControl(p, summary, 'j26-' + direction + '-form-summary')
      }
      step('J20 J26 W098', 'Reach the ' + direction + ' cheque detail actions by keyboard')
      await open(route)
      await detail(start)
      for (const viewport of sizes) {
        await size(viewport)
        await focusedControl(p, summary, 'j26-' + direction + '-actions-summary', { frame: viewport === mobile })
        await focusedControl(p, link, 'j26-' + direction + '-payment-link', { paymentLink: true })
      }
      await followSource(false)
      await open(route)
      await detail(start)

      for (const [type, prior, next, date, batches] of incoming ? [
        ['deposit', 'received', 'deposited', record.received_issued_date, 0],
        ['clear', 'deposited', 'cleared', record.due_date, 1],
        ['return', 'cleared', 'returned', shiftIsoDate(record.due_date, 1), 2]
      ] : [['cancel', 'issued', 'cancelled', record.received_issued_date, 1]]) {
        const undo = type === 'return' || type === 'cancel'
        const reason = `Synthetic J26 ${lang} ${type}`
        const button = transition(type)
        step('J20 J26 W098', 'Review and dismiss ' + direction + ' cheque ' + type)
        await size(undo ? desktop : mobile)
        const before = session.counts()
        if (undo) {
          check(clean(await summary.innerText()) === (incoming ? L.returnCheck : L.otherActions),
            'Summary distinguishes a cleared return from an uncashed cancellation')
          await focusedControl(p, summary, 'j26-' + type + '-summary')
          await p.keyboard.press('Enter')
          await button.waitFor()
          check((await p.locator('main [data-entry-form] details').innerText()).includes(incoming ? L.undoCleared : L.undo),
            'Expanded warning describes the precise reversal consequences')
        } else if (type === 'deposit') {
          const choices = await account.locator('option').evaluateAll(opts => opts.map(o => o.value))
          check((await p.locator('main').innerText()).includes(L.depositHelp) && await account.inputValue() === '' &&
            choices.includes(bankIlsId) && !choices.includes(cashIlsId) && !choices.includes(bankUsdId),
          'Deposit explains timing and offers the eligible ILS bank without cash or the USD bank')
        } else {
          check((await p.locator('main').innerText()).includes(L.clearHelp) && !await account.count(),
            'Clearance requires bank receipt and does not allow changing the deposit account')
        }
        const enteredDate = type === 'clear' ? shiftIsoDate(date, -1) : date
        await eventDate.fill(enteredDate)
        await note.fill(reason)
        await focusedControl(p, button, 'j26-dismiss-' + type)
        await expectConfirm(p, () => button.click(), false, L.prompt[type])
        db.delta(before)
        persisted(prior)
        check(await note.inputValue() === reason && await eventDate.inputValue() === enteredDate && !gate.blocked,
          'Dismissed confirmation preserves entered date and notes without submitting')
        if (!undo) {
          step('J20 J26 W098', 'Recover from ' + (type === 'deposit' ? 'missing deposit bank' : 'premature cheque clearance'))
          await submit(record, button, type, prior, type + '-validation')
          const field = type === 'deposit' ? account : eventDate
          const errorId = type === 'deposit' ? 'deposit-bank-error' : 'money-eventDate-error'
          await p.locator('#' + errorId).waitFor()
          const message = clean(await p.locator('#' + errorId).innerText())
          check(message && (type !== 'clear' || message === L.tooEarly) && await field.getAttribute('aria-invalid') === 'true' &&
            await field.getAttribute('aria-describedby') === errorId && await p.locator('main [data-form-attention][role="alert"]').isVisible() &&
            await note.inputValue() === reason && await eventDate.inputValue() === enteredDate &&
            clean(await status.innerText()) === L.status[prior], 'Localized field error and summary preserve the reviewed inputs and prior status')
          await focusedControl(p, field, 'j26-' + type + '-recovery', { automatic: true, frame: true })
          db.delta(before)
          persisted(prior)
          if (type === 'deposit') await account.selectOption(bankIlsId)
          else await eventDate.fill(date)
        }
        step('J20 J26 W098', 'Commit one ' + direction + ' cheque ' + type)
        check(await eventDate.inputValue() === date && await note.inputValue() === reason &&
          (type !== 'deposit' || await account.inputValue() === bankIlsId), 'Correct date, bank and note are ready for confirmation')
        await submit(record, button, type, prior, type)
        await status.filter({ hasText: L.status[next] }).waitFor()
        const expected = { check_events: 1, posting_batches: batches, posting_lines: batches * 2 }
        db.delta(before, expected)
        const current = db.events(record)
        const event = current.at(-1)
        check(same(current.slice(0, -1), history) && event.type === type && event.from === prior && event.to === next &&
          event.date === date && event.notes === reason && String(event.actor) === db.owner && Number(event.finished) === 1 &&
          (undo ? event.bank === null && event.ledger === null : String(event.bank) === bankIlsId && String(event.ledger) === db.ledger.bank) &&
          (type === 'clear' ? event.batch && exact(event.settlement) === exact(amount) && exact(event.fx) === '0' && exact(event.rate) === '1' :
            event.batch === null && event.settlement === null && event.fx === null && event.rate === null) &&
          (type === 'return') === (event.inverse !== null) && undo === (event.paymentInverse !== null),
        'One completed event retains its predecessor, date, actor, bank and exact economic effects', { prior, next, batches })
        history = current
        const payment = db.payment(record)
        if (type === 'clear') {
          clearance = db.posting(event.batch, 'check_event', event.id, date, amount, 'bank', 'checks_in_hand')
        }
        if (undo) {
          check(Number(payment.reversed) === 1 &&
            same(payment, { ...original, reversed: payment.reversed, inverse: event.paymentInverse, reason, actor: event.actor }),
            'Only the linked payment was reversed by this event with the confirmed reason')
          db.inverse(originalBatch, event.paymentInverse, date)
          if (incoming) clearanceInverse = db.inverse(clearance, event.inverse, date)
        } else {
          check(same(payment, original), 'Receipt stays posted and unchanged through deposit and clearance')
        }
        persisted(next, payment)
        await detail(next)
        await open(route)
        await detail(next)
        persisted(next, payment)
        if (undo) {
          step('J20 J26 W096 W098', 'Terminal ' + direction + ' cheque survives Back, reopen and linked payment navigation')
          await register('checks', record, L.status[next], record.check_number)
          step('J20 J26 W098', 'Reopened ' + direction + ' detail links to the reversed payment')
          await detail(next)
          for (const viewport of sizes) {
            await size(viewport)
            await focusedControl(p, link, 'j26-' + next + '-payment-link', { paymentLink: true, frame: true })
          }
          await followSource(true)
        }
        await size(desktop)
        const movements = clearance ? [[clearance, true]] : []
        if (clearanceInverse) movements.push([clearanceInverse, false])
        await movement('bank', route, movements)
        db.delta(before, expected)
        if (!undo) {
          await open(route)
          await detail(next)
        }
      }
    }
    step('J45 J20 J26 W095 W098', 'Final reversal and cheque settlement reconciliation')
    db.delta(initial, { check_events: 4, posting_batches: 5, posting_lines: 10 })
    check(attempts.size === 7 && same(untouched, protectedRows()) && same(reversed, session.transferRecord(transfer)) &&
      !gate.blocked && !gate.runtimeErrors, 'Five successful actions and two corrected validations left reviewed seed and payroll statuses unchanged')
    console.log(`VERIFY ${lang} transfer=reversed incoming=deposited-cleared-returned outgoing=cancelled journal_batches=5 events=4`)
  }

  const registerVisits = new Set()
  // Use the already reconciled owner session. Register reads cannot authorize saves.
  async function probeRegisters(p, gate) {
    gate.phase = 'j26_index'
    const registers = [
      ['W093', '/money/transfers', '#transfers-search', created.transfer, created.postedTransfer.transfer_number],
      ['W096', '/money/checks', '#checks-search', created.checkIn.public_id, spec.checkInNumber],
      ['W104', '/employees', '#employee-search', employeeMeta.public_id, spec.employeeName]
    ]
    for (const [key, route, selector, id, identity] of registers) {
      for (const size of sizes) {
        const employee = key === 'W104', cheque = key === 'W096'
        const hash = (employee ? '#employee-' : '#money-') + id
        const search = p.locator(selector)
        const rows = p.locator(employee ? 'main tr[data-row-surface]' : 'main li[id^="money-"]')
        const link = p.locator('main ' + hash + (employee ? '' : ' a.money-list-row'))
        const pageSize = p.locator('main .table-pagination select')
        const busy = search.locator('..').locator('span[role=status]')
        const active = p.locator(`main button[wire\\:click="$set('status', 'active')"]`)
        const status = p.locator('main select[wire\\:model\\.live="status"]')
        const flow = p.locator('main select[wire\\:model\\.live="direction"]')
        const from = p.locator('#filter-dateFrom'), to = p.locator('#filter-dateTo')
        const due = created.checkIn.due_date
        const expected = { q: identity, per_page: '100' }
        const width = size.width
        const observe = (ok, label) => {
          output[key].assertions.push({ stage, check: label, ok: !!ok, width })
          if (!ok) end(key, 'OPEN', width + 'px — ' + label)
        }
        const frame = async scene => {
          check(here(p) === route, 'Capture verified register pathname', { route, width })
          const name = key.toLowerCase() + '-' + scene
          await capture(p, name, [size], true)
          const evidence = output.frames[output[key].screenshots.at(-1)]
          evidence.route = route
          observe(!evidence.overflowWarning && !evidence.touchWarning, scene + ' fits viewport and meets mobile touch minimum')
        }
        const update = async trigger => {
          const response = await waitWire(p, trigger)
          check(!await response.finished(), 'Register update completed')
          await ready(p)
          await busy.waitFor({ state: 'hidden', timeout: 3000 })
        }
        const single = async () => await rows.count() === 1 && await link.isVisible() &&
          clean(await link.innerText()).includes(identity)
        const restored = async () => {
          const query = new URL(p.url()).searchParams
          return Object.entries(expected).every(([k, v]) => query.get(k) === v) &&
            await search.inputValue() === identity && await pageSize.inputValue() === '100' &&
            (!employee || await active.getAttribute('aria-pressed') === 'true') &&
            (!cheque || (await flow.inputValue() === 'incoming' && await status.inputValue() === 'returned' &&
              await from.inputValue() === due && await to.inputValue() === due))
        }
        step(key, 'Register search and recovery at ' + width)
        try {
          await p.setViewportSize(size)
          await go(p, route)
          await ready(p)
          await localized(p)
          check(ulid.test(id) && await link.count() === 1, 'Run-specific row exists on the register')
          await frame('register')
          let sawBusy = false
          gate.observeSearch = async () => {
            sawBusy = await busy.waitFor({ timeout: 1800 }).then(() => true, () => false)
            if (sawBusy) await frame('busy')
          }
          try {
            await update(() => search.fill('QA-NO-MATCH-903164'))
          } finally {
            gate.observeSearch = null
          }
          observe(sawBusy && !await busy.isVisible(), 'Search reports work in flight and clears after response')
          const message = employee
            ? (lang === 'ar' ? 'لا يوجد موظفون يطابقون البحث.' : 'No employees match these filters.')
            : (lang === 'ar' ? 'لا توجد نتائج مطابقة.' : 'No matching records.')
          const empty = p.locator(employee ? 'main tbody td[colspan]' : 'main ul > li:not([id])').filter({ hasText: message })
          observe(await rows.count() === 0 && await empty.isVisible(), 'Localized no-match state replaces all rows')
          await empty.first().scrollIntoViewIfNeeded({ timeout: 1500 }).catch(() => {})
          await frame('no-match')
          await update(() => search.locator('..').locator('button').click())
          observe(await search.inputValue() === '' && await link.isVisible(), 'Clear search restores original row')
          await update(() => search.fill(identity))
          observe(await single(), 'Exact search isolates the intended record')
          if (employee) {
            await update(() => p.locator(`main button[wire\\:click="$set('status', 'inactive')"]`).click())
            observe(await rows.count() === 0 && await empty.isVisible(), 'Inactive excludes the active employee')
            await update(() => active.click())
            expected.status = 'active'
          }
          if (cheque) {
            const quick = p.locator('main section[data-initial-filters] button[aria-pressed]').first()
            await update(() => quick.click())
            observe(await quick.getAttribute('aria-pressed') === 'true' && await rows.count() === 0 &&
              await empty.isVisible(), 'Open attention excludes the returned cheque')
            await update(() => quick.click())
            observe(await single(), 'Clearing attention recovers the returned cheque')
            await p.locator('main section[data-initial-filters] button[aria-expanded=false]').click()
            await update(() => flow.selectOption('outgoing'))
            observe(await rows.count() === 0, 'Outgoing excludes the incoming cheque')
            await update(() => flow.selectOption('incoming'))
            await update(() => status.selectOption('cancelled'))
            observe(await rows.count() === 0, 'Cancelled excludes the returned cheque')
            await update(() => status.selectOption('returned'))
            observe(await single(), 'Incoming and returned match the intended cheque')
            await update(() => from.fill(shiftIsoDate(due, 1)))
            observe(await rows.count() === 0, 'Date after due date excludes cheque')
            await update(() => from.fill(due))
            await update(() => to.fill(due))
            Object.assign(expected, { flow: 'incoming', status: 'returned', from: due, to: due })
          }
          step(key, 'Filtered row action and Back at ' + width)
          if (!await single()) {
            observe(false, 'Combined filters must recover one row before opening details')
            continue
          }
          await update(() => pageSize.selectOption('100'))
          observe(await restored(), 'Active filters and page size reflected in controls and URL')
          await link.scrollIntoViewIfNeeded()
          if (employee && size === mobile) {
            const toggle = rows.locator('[data-row-details-toggle]')
            const secondary = rows.locator('td.td-secondary').first()
            observe(!await secondary.isVisible(), 'Mobile employee card starts collapsed')
            await toggle.click()
            observe(await secondary.isVisible() && await toggle.getAttribute('aria-expanded') === 'true', 'Employee card expands')
            await frame('expanded')
            await toggle.click()
            observe(!await secondary.isVisible(), 'Employee card collapses')
          }
          await frame('filtered')
          const detail = route + '/' + id
          const navigate = async (action, path) => {
            const dest = new URL(await action.getAttribute('href'), p.url())
            check(local(dest) && dest.pathname === path, 'Action points to expected local route')
            await Promise.all([p.waitForURL(u => local(u) && u.pathname === path), action.click()])
            await ready(p)
            await localized(p)
          }
          await navigate(link, detail)
          observe(clean(await p.locator(employee ? 'main h1' : 'main h1 bdi').innerText()) === identity,
            'Detail heading identifies selected record')
          const back = p.locator(`main a[href$="${hash}"]`)
          if (await back.count() !== 1) {
            observe(false, 'Detail must provide one Back link to the original row')
            continue
          }
          await navigate(back, route)
          await frame('returned')
          const positioned = await link.evaluateAll(nodes => {
            if (nodes.length !== 1) return false
            const el = nodes[0], r = el.getBoundingClientRect()
            return r.top >= 0 && r.bottom <= innerHeight && r.left >= 0 && r.right <= innerWidth &&
              el.contains(document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2))
          })
          observe(new URL(p.url()).hash === hash && positioned && await single() && await restored(),
            'Back preserves filters and page size with the exact row visible and unobstructed')
          registerVisits.add(key + '-' + width)
        } catch (err) {
          if (err.name !== 'TimeoutError' || gate.blocked || gate.runtimeErrors || output[key].status === 'FAIL') throw err
          observe(false, 'Timed out during ' + stage)
        }
      }
    }
  }

  // 1. Guest gates across J28 & J26 routes
  await withContext('Guest authorization gates for payroll, transfers and checks', 'W093 W094 W096 W097 W104 W107 W108 W109 W110', async p => {
    for (const [key, route] of [
      ['W093', '/money/transfers'],
      ['W094', '/money/transfers/create'],
      ['W096', '/money/checks'],
      ['W097', '/money/checks/create/incoming'],
      ['W097', '/money/checks/create/outgoing'],
      ['W104', '/employees'],
      ['W107', '/employees/' + employeeMeta.public_id],
      ['W108', '/payroll/advances/create'],
      ['W109', '/payroll/salary-entries/create'],
      ['W110', '/payroll/salary-payments/create']
    ]) {
      step(key, 'Guest redirected to login')
      await go(p, route, 200, '/login')
      check(await p.locator('#email').isVisible(), 'Guest lands on sign-in without financial data')
    }
  })

  // 2. Owner J28: advance creation, salary allocation preview (exact due + currency isolation), statement & J20 reversal reviews
  await withContext('Owner J28 payroll advance, salary preview and statement', 'J28 J20 W104 W107 W108 W109 W110', async (p, gate) => {
    await login(p, gate)
    check(await p.locator('.app-company').first().getAttribute('title') === spec.companyName, 'Active company matches fixture')

    step('W104', 'Employees directory shows active synthetic employee')
    await go(p, '/employees')
    await ready(p)
    const dirLink = p.locator(`a#employee-${employeeMeta.public_id}`)
    check(await dirLink.count() === 1, 'Employee row present in directory')
    if (session.hasFundsFixtures) {
      check((await p.locator('table').innerText()).includes(spec.employeeDefaultSalaryFormatted), 'Owner sees salary column')
    }

    const payrollForm = p.locator('form[data-entry-start]')
    const submitPayroll = payrollForm.locator('button[type="submit"]')
    const initialPayrollFocus = async id => {
      await p.waitForFunction(id => document.activeElement?.id === id, id)
      check(await p.locator('#' + id).evaluate(el => document.activeElement === el), 'Desktop entry focuses the intended first field', { id })
    }
    const payrollFrames = async (name, target) => {
      for (const size of sizes) {
        await p.setViewportSize(size)
        await ready(p)
        await target.evaluate(el => el.scrollIntoView({ block: 'center', behavior: 'instant' }))
        check(await target.evaluate(el => {
          const r = el.getBoundingClientRect()
          return !document.activeElement?.matches('.app-skip-link') &&
            [r.top + 2, r.bottom - 2].every(y => el.contains(document.elementFromPoint(r.left + r.width / 2, y)))
        }), 'Payroll evidence visible between fixed bars without skip-link focus', { name, width: size.width })
        await capture(p, name, [size], true)
      }
      await p.setViewportSize(desktop)
    }
    const payrollBack = async prefix => {
      for (const size of sizes) {
        await p.setViewportSize(size)
        await ready(p)
        await verifyActionBar(p, submitPayroll, prefix)
        await focusedControl(p, p.locator('#' + prefix + '-notes'), 'j28-' + prefix + '-notes')
        await p.keyboard.press('Tab')
        await focusedControl(p, submitPayroll, 'j28-' + prefix + '-submit', { keyboardOnly: true, frame: true })
      }
      const back = p.locator('main [data-entry-form] header a')
      const destination = '/employees/' + employeeMeta.public_id
      check(new URL(await back.getAttribute('href'), origin).pathname === destination, 'Back targets original employee')
      await Promise.all([p.waitForURL(u => u.pathname === destination), back.click()])
      await ready(p)
      check(here(p) === destination && !await payrollForm.count(), 'Back leaves the unsaved form')
      await p.setViewportSize(desktop)
    }
    // Observe one real pending selection before forwarding through the existing context gate.
    // No save allowance is armed. A leaked save will be blocked by that gate.
    const guardedCurrency = async prefix => {
      const match = url => wireUpdate.test(url.pathname)
      let protectedSubmit = false
      const observe = async route => {
        try {
          protectedSubmit = await payrollForm.evaluate(form => {
            const button = form.querySelector('button[type="submit"]')
            if (!form.querySelector(':scope > fieldset').disabled || !button.disabled) return false
            form.requestSubmit()
            return true
          })
        } finally { await route.fallback() }
      }
      await p.route(match, observe, { times: 1 })
      try {
        await waitWire(p, () => p.locator('#' + prefix + '-currency').selectOption('USD'))
      } finally { await p.unroute(match, observe) }
      await waitPaymentFormReady(p)
      const review = lang === 'ar' ? 'لم يتم الحفظ. راجع المبالغ المحدّثة ثم أعد الحفظ.' : 'Not saved. Review the updated amounts and submit again.'
      check(protectedSubmit && !gate.blocked && await payrollForm.getByText(review, { exact: true }).isVisible() &&
        await submitPayroll.isEnabled(), 'Pending currency update blocks submission and asks for review after recovery', { prefix })
    }
    const methods = async prefix => {
      const field = suffix => p.locator('#' + prefix + '-' + suffix)
      const choose = async method => {
        await waitWire(p, () => field('method-' + method).check())
        await waitPaymentFormReady(p)
        check(await field('method-' + method).isChecked(), 'Outgoing method selected', { prefix, method })
      }
      await choose('bank')
      await field('account').selectOption(bankIlsId)
      const options = await field('account').evaluate(el => [...el.options].map(o => o.value))
      check(!options.includes(cashIlsId) && !options.includes(bankUsdId) && await field('account').inputValue() === bankIlsId,
        'Bank transfer offers the ILS bank and excludes cash and USD')
      await choose('check')
      check(!await field('account').count() && await field('drawn-bank').inputValue() === bankIlsId &&
        await field('check-number').isVisible() && await field('due-date').isVisible(), 'Cheque retains selected bank and requires instrument details')
      await payrollFrames('j28-' + prefix + '-check', field('check-number'))
      await choose('cash')
      check(!await field('check-number').count() && !await field('drawn-bank').count() &&
        await field('account').locator('option[value="' + cashIlsId + '"]').count() === 1, 'Cash restores cash choices and removes cheque fields')
    }

    const submitRejected = async (gate, { phase, route, button, validatePayload, expectedErrors = [], summaryFragment = null, expectedFocusId = null, summaryFocus = false, countsBefore, label }) => {
      check(!gate.validationSubmit && gate.phase === phase && here(p) === route &&
        await button.isEnabled() && !gate.blocked && !gate.runtimeErrors,
        'Armed rejected server submission on expected form', { label, route })
      gate.validationSubmit = { approved: true, sent: false, phase, route, validatePayload }
      let res
      try {
        res = await waitWire(p, () => button.click(), 'save')
      } finally {
        const wasSent = gate.validationSubmit?.sent === true
        gate.validationSubmit = null
        check(wasSent && here(p) === route && !gate.blocked && !gate.runtimeErrors,
          'Single malformed save rejected without leaving route or blocking unrelated traffic', { label, route })
      }
      const payload = await res.json().catch(() => null)
      check(!payload?.components?.[0]?.effects?.redirect, 'Rejected server submit issued no redirect', { label })
      await waitPaymentFormReady(p)
      const summary = p.locator('main [data-form-attention][role="alert"]')
      await summary.waitFor({ state: 'visible' })
      const summaryText = clean(await summary.innerText())
      const summaryLocaleOk = lang === 'ar' ? /[\u0600-\u06ff]/.test(summaryText) : !/[\u0600-\u06ff]/.test(summaryText)
      check(summaryText.length > 0 && summaryLocaleOk && (!summaryFragment || summaryText.includes(summaryFragment)),
        'Error summary is visible, localized and matches expected rejection', { label })
      for (const { fieldId, errorId, messageFragment = null, expectInvalidAttr = true } of expectedErrors) {
        const targetErrorId = errorId || fieldId + '-error'
        const errNode = p.locator('#' + targetErrorId + '[role="alert"]')
        await errNode.waitFor({ state: 'visible' })
        const errState = await p.evaluate(([fId, eId, isAr]) => {
          const el = document.getElementById(fId)
          const err = document.getElementById(eId)
          const text = (err?.innerText || '').trim()
          return {
            text,
            invalid: el?.getAttribute('aria-invalid') === 'true',
            linked: (el?.getAttribute('aria-describedby') || '').split(/\s+/).includes(eId),
            nonEmpty: text.length > 0,
            localeMatch: /[\u0600-\u06ff]/.test(text) === isAr
          }
        }, [fieldId, targetErrorId, lang === 'ar'])
        check(errState.nonEmpty && errState.localeMatch &&
          (!expectInvalidAttr || (errState.invalid && errState.linked)) &&
          (!messageFragment || errState.text.includes(messageFragment)),
          'Rejected field shows localized linked alert', { label, fieldId, errorId: targetErrorId })
      }
      if (summaryFocus) {
        await focusedControl(p, summary, label + '-summary-focus', { automatic: true, summaryFocus: true, frame: true })
      } else if (expectedFocusId) {
        const focusEl = p.locator('#' + expectedFocusId)
        await p.waitForFunction(id => document.activeElement?.id === id, expectedFocusId)
        await focusedControl(p, focusEl, label + '-field-focus', { automatic: true, frame: true })
      }
      check(JSON.stringify(session.counts()) === JSON.stringify(countsBefore),
        'Rejected server submission caused zero DB writes', { label })
      return summary
    }

    // J28: Record authorized cash advance on dedicated locale employee
    step('J28 W108', 'Authorized employee advance form and currency guard')
    gate.phase = 'j28_advance'
    const beforeAdv = session.counts()
    await go(p, '/payroll/advances/create?employee=' + employeeMeta.public_id)
    await waitPaymentFormReady(p)
    check(await p.locator('#employee-advance-employee').inputValue() === String(employeeMeta.id), 'Employee preselected via query')
    await initialPayrollFocus('employee-advance-amount')
    await payrollFrames('j28-advance-form', p.locator('#employee-advance-amount'))
    await methods('employee-advance')

    // Currency switch ILS -> USD reveals exchange rate, then back to ILS restores rate=1
    await guardedCurrency('employee-advance')
    check(await p.locator('#employee-advance-exchange-rate').isVisible(), 'Foreign currency reveals exchange rate field')
    if (bankUsdId) {
      step('J28 W108', 'Advance USD zero exchange rate rejected by server and cleared on ILS return')
      await waitWire(p, () => p.locator('#employee-advance-method-bank').check())
      await waitPaymentFormReady(p)
      if (await p.locator('#employee-advance-account').inputValue() === '') {
        await p.locator('#employee-advance-account').selectOption(bankUsdId)
      }
      check(await p.locator('#employee-advance-currency').inputValue() === 'USD' &&
        await p.locator('#employee-advance-account').inputValue() === bankUsdId, 'USD bank selected before rate rejection')
      await p.locator('#employee-advance-amount').fill('10.00')
      await p.locator('#employee-advance-exchange-rate').fill('0')
      check(await p.locator('main [data-form-attention]').count() === 0, 'Fresh form before USD rate rejection')
      await submitRejected(gate, {
        phase: 'j28_advance',
        route: '/payroll/advances/create',
        button: submitPayroll,
        label: 'j28-advance-bad-rate',
        countsBefore: beforeAdv,
        summaryFragment: L.ratePositive,
        expectedFocusId: 'employee-advance-exchange-rate',
        expectedErrors: [{ fieldId: 'employee-advance-exchange-rate', messageFragment: L.ratePositive }],
        validatePayload: (data, updates) =>
          String(fieldVal(data, updates, 'employeeId')) === String(employeeMeta.id) &&
          fieldVal(data, updates, 'currencyCode') === 'USD' &&
          fieldVal(data, updates, 'paymentMethod') === 'bank' &&
          String(fieldVal(data, updates, 'moneyAccountId') ?? '') === bankUsdId &&
          exactEq(fieldVal(data, updates, 'amount'), '10.00') &&
          String(fieldVal(data, updates, 'exchangeRate') ?? '') === '0'
      })
      check(await p.locator('#employee-advance-amount').inputValue() === '10.00' &&
        await p.locator('#employee-advance-exchange-rate').inputValue() === '0', 'USD rate rejection retained entered amount and rate')
      await payrollFrames('j28-advance-bad-rate', p.locator('#employee-advance-exchange-rate-error'))
    }
    await waitWire(p, () => p.locator('#employee-advance-currency').selectOption('ILS'))
    await waitPaymentFormReady(p)
    check(await p.locator('#employee-advance-exchange-rate').count() === 0 &&
      await p.locator('main [data-form-attention]').count() === 0, 'Base currency hides exchange rate field and clears rate error')
    if (bankUsdId) {
      await waitWire(p, () => p.locator('#employee-advance-method-cash').check())
      await waitPaymentFormReady(p)
    }

    await payrollBack('employee-advance')
    check(JSON.stringify(session.counts()) === JSON.stringify(beforeAdv), 'Advance method preview and Back leave counts unchanged')
    await go(p, '/payroll/advances/create?employee=' + employeeMeta.public_id)
    await waitPaymentFormReady(p)
    check(await p.locator('#employee-advance-employee').inputValue() === String(employeeMeta.id) &&
      await p.locator('#employee-advance-method-cash').isChecked(), 'Reopened advance belongs to intended employee and uses cash')

    // Reject negative amount and missing cash account on server, verify focus, retention and zero DB writes, then correct in place
    step('J28 W108', 'Advance negative amount and missing account rejected by server, then corrected')
    await p.locator('#employee-advance-amount').fill('-5.00')
    await p.locator('#employee-advance-account').selectOption('')
    await p.locator('#employee-advance-notes').fill(spec.advanceNote)
    check(await p.locator('main [data-form-attention]').count() === 0, 'Fresh form before ILS advance validation rejection')
    await submitRejected(gate, {
      phase: 'j28_advance',
      route: '/payroll/advances/create',
      button: submitPayroll,
      label: 'j28-advance-invalid',
      countsBefore: beforeAdv,
      expectedFocusId: 'employee-advance-amount',
      expectedErrors: [
        { fieldId: 'employee-advance-amount', messageFragment: L.amountGtZero },
        { fieldId: 'employee-advance-account' }
      ],
      validatePayload: (data, updates) => {
        const acct = fieldVal(data, updates, 'moneyAccountId')
        return String(fieldVal(data, updates, 'employeeId')) === String(employeeMeta.id) &&
          fieldVal(data, updates, 'currencyCode') === 'ILS' &&
          fieldVal(data, updates, 'paymentMethod') === 'cash' &&
          String(fieldVal(data, updates, 'amount') ?? '') === '-5.00' &&
          (acct === '' || acct === null || acct === undefined)
      }
    })
    check(await p.locator('#employee-advance-employee').inputValue() === String(employeeMeta.id) &&
      await p.locator('#employee-advance-amount').inputValue() === '-5.00' &&
      await p.locator('#employee-advance-account').inputValue() === '' &&
      await p.locator('#employee-advance-notes').inputValue() === spec.advanceNote &&
      await p.locator('#employee-advance-method-cash').isChecked(),
      'Rejected advance retained employee, method, amount and notes')
    await payrollFrames('j28-advance-invalid', p.locator('main [data-form-attention][role="alert"]'))

    // Correct only invalid amount and account; rely on retained employee and notes
    await p.locator('#employee-advance-amount').fill(spec.advanceAmount)
    await p.locator('#employee-advance-account').selectOption(cashIlsId)
    check(await p.locator('#employee-advance-notes').inputValue() === spec.advanceNote &&
      JSON.stringify(session.counts()) === JSON.stringify(beforeAdv), 'Correction keeps notes with zero prior writes')

    gate.allowSingleSave = true
    const advNav = p.waitForURL(u => u.pathname === '/employees/' + employeeMeta.public_id, { timeout: 20000 })
    await waitWire(p, () => p.locator('form[data-entry-start="amount"] button[type="submit"]').click(), 'save')
    await advNav
    await ready(p)

    const afterAdv = session.counts()
    createdAdvance = session.advanceRecordByNote(spec.advanceNote)
    created.advance = createdAdvance
    check(
      afterAdv.employee_advances === beforeAdv.employee_advances + 1 &&
      afterAdv.posting_batches === beforeAdv.posting_batches + 1 &&
      afterAdv.posting_lines === beforeAdv.posting_lines + 2 &&
      createdAdvance.status === 'posted' &&
      createdAdvance.payment_method === 'cash' &&
      createdAdvance.currency_code === 'ILS' &&
      exact(createdAdvance.amount) === exact(spec.advanceAmount) &&
      exact(createdAdvance.batch_debit) === exact(spec.advanceAmount) &&
      exact(createdAdvance.batch_credit) === exact(spec.advanceAmount),
      'Single balanced employee advance posted'
    )
    console.log(`POSTED ${lang} advance=${createdAdvance.advance_number} amount=${spec.advanceAmount} balanced=true`)

    // J28: Salary entry preview — excess advance rejected, exact net payable preview, currency switch clears advance
    step('J28 W109', 'Salary allocation preview and exact due calculation')
    gate.phase = 'j28_salary_preview'
    const beforePreview = session.counts()
    await go(p, '/payroll/salary-entries/create?employee=' + employeeMeta.public_id)
    await waitPaymentFormReady(p)
    await initialPayrollFocus('salary-entry-employee')
    const allocInput = p.locator(`#salary-entry-advance-${createdAdvance.id}`)
    await allocInput.waitFor()
    const summaryText = async () => clean(await p.locator('dl[role="status"]').innerText())

    await waitWire(p, () => p.locator('#salary-entry-bonus').fill(spec.bonus))
    await waitWire(p, () => p.locator('#salary-entry-deduction').fill(spec.deduction))
    if (session.hasFundsFixtures) {
      check(exact(await p.locator('#salary-entry-base-salary').inputValue()) === exact(spec.employeeDefaultSalary), 'Default salary prefilled for owner')
    } else {
      await waitWire(p, () => p.locator('#salary-entry-base-salary').fill(spec.employeeDefaultSalary))
    }

    // Excess advance allocation must warn and prevent valid preview total
    await waitWire(p, () => allocInput.fill(spec.advanceExcess))
    await p.locator(`#salary-entry-advance-${createdAdvance.id}-error[role="alert"]`).waitFor()
    check((await p.locator(`#salary-entry-advance-${createdAdvance.id}-error`).innerText()).includes(L.advanceExcessMsg), 'Excess advance allocation rejected in preview')

    const totals = async (earned, applied, net, currency) => {
      const values = (await p.locator('dl[role="status"] dd bdi[dir="ltr"]').allInnerTexts()).map(clean)
      check(JSON.stringify(values) === JSON.stringify([earned, applied, net].map(x => x + ' ' + currency)),
        'Earned, applied and net amounts match in order and currency', { currency })
    }
    const allocationError = 'salary-entry-advance-' + createdAdvance.id + '-error'
    check(await allocInput.getAttribute('aria-invalid') === 'true' && await allocInput.getAttribute('aria-describedby') === allocationError,
      'Advance allocation identifies its localized error')
    await totals(spec.expectedEarned, '—', '—', 'ILS')
    await payrollFrames('j28-salary-excess', p.locator('#' + allocationError))

    // Real server rejection on excess advance allocation -> summary alert, focus on invalid allocation, zero DB writes
    step('J28 W109', 'Salary excess advance rejected by server without writes')
    check(await p.locator('main [data-form-attention]').count() === 0, 'Fresh form before salary excess rejection')
    await submitRejected(gate, {
      phase: 'j28_salary_preview',
      route: '/payroll/salary-entries/create',
      button: submitPayroll,
      label: 'j28-salary-excess',
      countsBefore: beforePreview,
      summaryFragment: L.reviewSalary,
      expectedFocusId: 'salary-entry-advance-' + createdAdvance.id,
      expectedErrors: [{ fieldId: 'salary-entry-advance-' + createdAdvance.id, errorId: allocationError, messageFragment: L.advanceExcessMsg }],
      validatePayload: (data, updates) =>
        String(fieldVal(data, updates, 'employeeId')) === String(employeeMeta.id) &&
        fieldVal(data, updates, 'currencyCode') === 'ILS' &&
        exactEq(fieldVal(data, updates, 'advanceAllocations.' + createdAdvance.id), spec.advanceExcess)
    })
    check(exactEq(await p.locator('#salary-entry-base-salary').inputValue(), spec.employeeDefaultSalary) &&
      exactEq(await p.locator('#salary-entry-bonus').inputValue(), spec.bonus) &&
      exactEq(await p.locator('#salary-entry-deduction').inputValue(), spec.deduction) &&
      exactEq(await allocInput.inputValue(), spec.advanceExcess),
      'Salary excess rejection retained earnings, deduction and advance input')
    await payrollFrames('j28-salary-excess-rejected', p.locator('main [data-form-attention][role="alert"]'))

    // Valid partial advance allocation -> exact earned / applied / net payable
    step('J28 W109', 'Salary allocation preview and exact due calculation')
    await waitWire(p, () => allocInput.fill(spec.advanceApplied))
    await p.waitForFunction(expected => document.querySelector('dl[role="status"]')?.innerText?.includes(expected), spec.expectedNetPayable)
    const previewNow = await summaryText()
    check(
      previewNow.includes(spec.expectedEarned) &&
      previewNow.includes(spec.advanceApplied) &&
      previewNow.includes(spec.expectedNetPayable) &&
      previewNow.includes('ILS'),
      'Salary allocation preview shows exact earned, advance applied and net payable'
    )
    check(await allocInput.getAttribute('aria-invalid') === 'false' && !await p.locator('#' + allocationError).count(),
      'Correcting allocation clears error and invalid state')
    await totals(spec.expectedEarned, spec.advanceApplied, spec.expectedNetPayable, 'ILS')
    await payrollFrames('j28-salary-preview', p.locator('dl[role="status"]'))

    await waitWire(p, () => allocInput.locator('xpath=ancestor::tr').locator('button[type="button"]').click())
    await p.waitForFunction(([id, amount]) => document.getElementById(id)?.value === amount,
      ['salary-entry-advance-' + createdAdvance.id, spec.advanceAmount])
    await totals(spec.expectedEarned, spec.advanceAmount, lang === 'ar' ? '2,450.00' : '2,520.00', 'ILS')

    // Currency switch to USD isolates ILS advances
    await guardedCurrency('salary-entry')
    check(await allocInput.count() === 0, 'Switching salary currency to USD hides ILS advance allocation')

    await totals(spec.expectedEarned, '0.00', spec.expectedEarned, 'USD')
    await waitWire(p, () => p.locator('#salary-entry-currency').selectOption('ILS'))
    await waitPaymentFormReady(p)
    check(await allocInput.inputValue() === '', 'Returning to ILS does not reuse an earlier allocation')
    await totals(spec.expectedEarned, '0.00', spec.expectedEarned, 'ILS')

    // Real server field-validation rejection: period end before period start, then correct in place
    step('J28 W109', 'Salary period end before start rejected by server, then corrected')
    check(await p.locator('main [data-form-attention]').count() === 0, 'Currency switch cleared prior salary rejection summary')
    const origPeriodStart = await p.locator('#salary-entry-period-start').inputValue()
    const origPeriodEnd = await p.locator('#salary-entry-period-end').inputValue()
    const badPeriodEnd = shiftIsoDate(origPeriodStart, -1)
    check(badPeriodEnd < origPeriodStart, 'Invalid period end precedes period start')
    await p.locator('#salary-entry-period-end').fill(badPeriodEnd)
    await submitRejected(gate, {
      phase: 'j28_salary_preview',
      route: '/payroll/salary-entries/create',
      button: submitPayroll,
      label: 'j28-salary-period',
      countsBefore: beforePreview,
      summaryFragment: L.afterOrEqual,
      expectedFocusId: 'salary-entry-period-end',
      expectedErrors: [{ fieldId: 'salary-entry-period-end', messageFragment: L.afterOrEqual }],
      validatePayload: (data, updates) =>
        String(fieldVal(data, updates, 'employeeId')) === String(employeeMeta.id) &&
        fieldVal(data, updates, 'currencyCode') === 'ILS' &&
        String(fieldVal(data, updates, 'periodEnd') ?? '') === badPeriodEnd &&
        badPeriodEnd < String(fieldVal(data, updates, 'periodStart') ?? '')
    })
    check(await p.locator('#salary-entry-period-start').inputValue() === origPeriodStart &&
      await p.locator('#salary-entry-period-end').inputValue() === badPeriodEnd &&
      exactEq(await p.locator('#salary-entry-base-salary').inputValue(), spec.employeeDefaultSalary) &&
      exactEq(await p.locator('#salary-entry-bonus').inputValue(), spec.bonus) &&
      exactEq(await p.locator('#salary-entry-deduction').inputValue(), spec.deduction),
      'Period rejection retained salary amounts and period dates')
    await payrollFrames('j28-salary-period-error', p.locator('#salary-entry-period-end-error'))
    await p.locator('#salary-entry-period-end').fill(origPeriodEnd)
    check(await p.locator('#salary-entry-period-end').inputValue() === origPeriodEnd, 'Period end corrected back to valid range')

    await payrollBack('salary-entry')

    // Verify zero DB side effects from preview-only salary entry
    check(JSON.stringify(session.counts()) === JSON.stringify(beforePreview), 'Salary allocation preview caused zero DB writes')
    console.log(`REVIEW ${lang} salary_preview earned=${spec.expectedEarned} applied=${spec.advanceApplied} net=${spec.expectedNetPayable}`)

    // J28: Salary payment page opens cleanly for owner (W110)
    step('W110', 'Salary payment form accessible to authorized owner')
    gate.phase = 'j28_salary_pay_view'
    await go(p, '/payroll/salary-payments/create?employee=' + employeeMeta.public_id)
    await waitPaymentFormReady(p)
    check(await p.locator('#salary-payment-employee').inputValue() === String(employeeMeta.id), 'Salary payment form preselects employee')

    await initialPayrollFocus('salary-payment-employee')
    const payEmployee = p.locator('#salary-payment-employee')
    const paying = payrollForm.locator('div[role="status"][aria-atomic="true"] > bdi[dir="ltr"]')
    const noUnpaid = lang === 'ar' ? 'لا توجد قيود رواتب مستحقة غير مدفوعة لهذا الموظف بهذه العملة.' : 'No unpaid salary entries for this employee in this currency.'
    const chooseEmployee = lang === 'ar' ? 'اختر الموظف لعرض الرواتب المستحقة.' : 'Select an employee to see unpaid salaries.'
    const emptyPayment = async (message, currency) => {
      check(await payrollForm.getByText(message, { exact: true }).isVisible() &&
        !await payrollForm.locator('input[id^="salary-payment-entry-"]').count() &&
        clean(await paying.innerText()) === '— ' + currency, 'No allocatable salary and no payable total', { currency })
    }
    const selectPayEmployee = async id => {
      await waitWire(p, () => payEmployee.selectOption(String(id)))
      await waitPaymentFormReady(p)
      check(await payEmployee.inputValue() === String(id), 'Payment employee selection persisted')
    }
    await emptyPayment(noUnpaid, 'ILS')
    await payrollFrames('j28-salary-payment', paying)
    await selectPayEmployee('')
    await emptyPayment(chooseEmployee, 'ILS')
    await selectPayEmployee(session.fx.employee.id)
    await emptyPayment(noUnpaid, 'ILS')
    check(!(await payrollForm.innerText()).includes(session.fx.payroll_salary_entry.salary_number),
      'Fully settled seeded salary cannot be allocated again')
    await guardedCurrency('salary-payment')
    await emptyPayment(noUnpaid, 'USD')
    check(await p.locator('#salary-payment-exchange-rate').isVisible(), 'USD payment requires exchange rate')
    await payrollFrames('j28-salary-payment-usd', paying)
    await waitWire(p, () => p.locator('#salary-payment-currency').selectOption('ILS'))
    await waitPaymentFormReady(p)
    if (session.hasFundsFixtures) await selectPayEmployee(employeeMeta.id)
    await emptyPayment(noUnpaid, 'ILS')
    step('W110', 'Unpaid salary payment preview, excess recovery and clearing')
    const { employee_unpaid: unpaidEmployee, unpaid_entry: unpaidEntry } = session.fx.funds_qa
    const unpaidState = () => session.sql(
      `SELECT e.status, e.net_payable = 1834.56, COUNT(a.id) FROM salary_entries e ` +
      `LEFT JOIN salary_payment_allocations a ON a.company_id=e.company_id AND a.salary_entry_id=e.id ` +
      `WHERE e.company_id=${session.companyId} AND e.id=${unpaidEntry.id} AND e.employee_id=${unpaidEmployee.id} ` +
      `AND e.currency_code='ILS' GROUP BY e.id,e.status,e.net_payable`
    )
    check(unpaidState() === 'posted\t1\t0', 'Dedicated salary is posted and entirely unpaid')
    const payId = 'salary-payment-entry-' + unpaidEntry.id
    const allocation = payrollForm.locator('#' + payId)
    const payRow = allocation.locator('xpath=ancestor::tr')
    const left = payRow.locator('p[role="status"] > bdi[dir="ltr"]')
    const payError = payrollForm.locator('#' + payId + '-error[role="alert"]')
    const cleared = async () => {
      check(await payrollForm.locator('input[id^="salary-payment-entry-"]').count() === 1 &&
        await allocation.isVisible() && await allocation.inputValue() === '' &&
        clean(await payRow.locator('td:first-child > bdi').first().innerText()) === unpaidEntry.salary_number &&
        clean(await payRow.locator('td:nth-child(2) > bdi').innerText()) === '1,834.56 ILS' &&
        clean(await paying.innerText()) === '0.00 ILS' && !await left.count() && !await payError.count(),
        'Only the unpaid entry is available with no prior allocation or error')
    }
    const partial = async () => {
      await waitWire(p, () => allocation.fill('321.09'))
      await waitPaymentFormReady(p)
      await left.waitFor()
      check(await allocation.inputValue() === '321.09' && clean(await paying.innerText()) === '321.09 ILS' &&
        clean(await left.innerText()) === '1,513.47 ILS' && !await payError.count() &&
        await allocation.getAttribute('aria-invalid') === 'false' && !await allocation.getAttribute('aria-describedby'),
        'Exact payment and remaining salary shown with no invalid state')
    }
    await selectPayEmployee(unpaidEmployee.id)
    await cleared()
    const rangePlacement = await payRow.locator('td:first-child p bdi').first().evaluate(el => {
      const content = el.firstChild
      const date = [...el.textContent.matchAll(/\d{4}-\d{2}-\d{2}/g)]
      if (date.length !== 2 || !content || content.nodeType !== Node.TEXT_NODE) return null
      const [start, end] = date.map(d => {
        const range = document.createRange()
        range.setStart(content, d.index)
        range.setEnd(content, d.index + d[0].length)
        const box = range.getBoundingClientRect()
        return { x: box.x, y: box.y, width: box.width }
      })
      return { start, end, chronological: date[0][0] < date[1][0], direction: getComputedStyle(el).direction }
    })
    check(rangePlacement && rangePlacement.direction === 'ltr' && rangePlacement.chronological &&
      rangePlacement.start.width && rangePlacement.end.width &&
      (rangePlacement.start.y < rangePlacement.end.y || (rangePlacement.start.y === rangePlacement.end.y &&
        rangePlacement.start.x < rangePlacement.end.x)), 'Salary period is chronological on screen in either language', { rangePlacement })
    // Real server rejection: empty allocation focuses error summary (no invalid field), zero DB writes
    step('W110', 'Salary payment zero allocation rejected by server with summary focus')
    check(await p.locator('#salary-payment-account').inputValue() === cashIlsId &&
      await p.locator('main [data-form-attention]').count() === 0, 'Cash account ready and no prior error summary')
    await submitRejected(gate, {
      phase: 'j28_salary_pay_view',
      route: '/payroll/salary-payments/create',
      button: submitPayroll,
      label: 'j28-salary-payment-empty',
      countsBefore: beforePreview,
      summaryFragment: L.allocationRequired,
      summaryFocus: true,
      validatePayload: (data, updates) => {
        const rawAlloc = fieldVal(data, updates, 'entryAllocations.' + unpaidEntry.id)
        return String(fieldVal(data, updates, 'employeeId')) === String(unpaidEmployee.id) &&
          fieldVal(data, updates, 'currencyCode') === 'ILS' &&
          String(fieldVal(data, updates, 'moneyAccountId') ?? '') === cashIlsId &&
          (rawAlloc === undefined || rawAlloc === null || String(rawAlloc).trim() === '')
      }
    })
    check(unpaidState() === 'posted\t1\t0', 'Zero allocation rejection left salary unpaid')
    await payrollFrames('j28-salary-payment-empty-rejected', p.locator('main [data-form-attention][role="alert"]'))
    // Reset validation state via employee switch so the excess rejection tests fresh focus
    await selectPayEmployee(employeeMeta.id)
    await emptyPayment(noUnpaid, 'ILS')
    await selectPayEmployee(unpaidEmployee.id)
    await cleared()
    check(await p.locator('main [data-form-attention]').count() === 0, 'Employee switch cleared prior payment error summary')

    step('W110', 'Unpaid salary payment preview, excess rejection, recovery and clearing')
    await partial()
    await payrollFrames('j28-salary-payment-partial', left)
    await waitWire(p, () => allocation.fill('1834.57'))
    await waitPaymentFormReady(p)
    await payError.waitFor()
    check(clean(await payError.innerText()) === L.overpaid &&
      await allocation.getAttribute('aria-invalid') === 'true' && await allocation.getAttribute('aria-describedby') === payId + '-error' &&
      !await left.count() && clean(await paying.innerText()) === '— ILS',
      'One cent excess suppresses payment and remainder and identifies localized error')
    await payrollFrames('j28-salary-payment-excess', payError)
    // Real server rejection on 1-cent excess -> summary alert, focus on allocation field, zero DB writes
    await submitRejected(gate, {
      phase: 'j28_salary_pay_view',
      route: '/payroll/salary-payments/create',
      button: submitPayroll,
      label: 'j28-salary-payment-excess',
      countsBefore: beforePreview,
      summaryFragment: L.reviewPayment,
      expectedFocusId: payId,
      expectedErrors: [{ fieldId: payId, errorId: payId + '-error', messageFragment: L.overpaid }],
      validatePayload: (data, updates) =>
        String(fieldVal(data, updates, 'employeeId')) === String(unpaidEmployee.id) &&
        fieldVal(data, updates, 'currencyCode') === 'ILS' &&
        exactEq(fieldVal(data, updates, 'entryAllocations.' + unpaidEntry.id), '1834.57')
    })
    check(await allocation.inputValue() === '1834.57' && unpaidState() === 'posted\t1\t0',
      'Excess payment rejection retained entered value without allocating salary')
    await payrollFrames('j28-salary-payment-excess-rejected', p.locator('main [data-form-attention][role="alert"]'))
    await partial()
    await payrollFrames('j28-salary-payment-recovered', paying)
    await waitWire(p, () => p.locator('#salary-payment-currency').selectOption('USD'))
    await waitPaymentFormReady(p)
    await emptyPayment(noUnpaid, 'USD')
    await waitWire(p, () => p.locator('#salary-payment-currency').selectOption('ILS'))
    await waitPaymentFormReady(p)
    await cleared()
    check(await p.locator('main [data-form-attention]').count() === 0, 'Currency switch cleared payment error summary')
    await partial()
    await selectPayEmployee(employeeMeta.id)
    await emptyPayment(noUnpaid, 'ILS')
    await selectPayEmployee(unpaidEmployee.id)
    await cleared()
    await selectPayEmployee(employeeMeta.id)
    await emptyPayment(noUnpaid, 'ILS')
    await methods('salary-payment')
    await selectPayEmployee(unpaidEmployee.id)
    await cleared()
    await partial()
    await payrollBack('salary-payment')
    check(unpaidState() === 'posted\t1\t0', 'Back preserved the entire salary without any payment allocation')
    check(JSON.stringify(session.counts()) === JSON.stringify(beforePreview) && !gate.blocked && !gate.runtimeErrors,
      'Salary forms exited without new records, blocked requests or runtime errors')

    // J28 + J20: Employee detail overview, salaries, statement, advances tab, Back link, and reversal reviews cancelled
    step('J28 J20 W107', 'Employee detail overview, Back link, tabs, statement and advance reversal review')
    gate.phase = 'j28_detail_review'
    await go(p, '/employees/' + employeeMeta.public_id)
    await ready(p)
    const empBack = p.locator(`main header a[href$="/employees#employee-${employeeMeta.public_id}"]`)
    const overviewPanel = p.locator('#panel-employee')
    check(await p.locator('#tab-employee-overview').getAttribute('aria-selected') === 'true' &&
      await overviewPanel.getAttribute('aria-labelledby') === 'tab-employee-overview' &&
      (await overviewPanel.innerText()).includes(spec.employeeDefaultSalaryFormatted) &&
      (await overviewPanel.innerText()).includes('ILS') &&
      clean(await p.locator('main h1').innerText()) === spec.employeeName &&
      (await p.locator('main header').innerText()).includes(spec.employeeCode),
      'Employee overview displays identity and salary for authorized owner')
    await capture(p, 'j28-employee-overview', sizes)
    for (const size of sizes) {
      await p.setViewportSize(size)
      await ready(p)
      await focusedControl(p, empBack, 'w107-employee-back-' + size.width)
    }
    await p.setViewportSize(desktop)

    await waitWire(p, () => p.locator('#tab-employee-statement').click())
    await ready(p)
    check((await p.locator('#panel-employee').innerText()).includes(createdAdvance.advance_number), 'Statement lists posted advance')
    await capture(p, 'j28-employee-statement')

    await waitWire(p, () => p.locator('#tab-employee-advances').click())
    await p.locator(`#review-advance-${createdAdvance.id}`).waitFor()
    await openAndCancelReversal(
      p,
      `#review-advance-${createdAdvance.id}`,
      [L.effectAdvance, createdAdvance.advance_number, spec.advanceAmount, spec.employeeName],
      'j20-advance-review',
      false,
      'employee_advances',
      createdAdvance.id
    )

    // J20: Seeded EMP-001 salaries section at 390/1363, blocked salary entry reversal, payment reversal review & cancel, and employee Back
    step('J20 W107', 'Seeded employee salaries section, blocked reversal review, payment review and Back')
    await go(p, '/employees/' + session.fx.employee.public_id + '?tab=salaries')
    await ready(p)
    const seededEntryId = Number(session.fx.payroll_salary_entry.id)
    const seededPayId = Number(session.fx.payroll_salary_payment.id)
    const salariesText = await p.locator('#panel-employee').innerText()
    check(await p.locator('#tab-employee-salaries').getAttribute('aria-selected') === 'true' &&
      await p.locator('#panel-employee').getAttribute('aria-labelledby') === 'tab-employee-salaries' &&
      salariesText.includes(session.fx.payroll_salary_entry.salary_number) &&
      salariesText.includes('3,000.00') &&
      salariesText.includes('300.00') &&
      salariesText.includes('2,700.00') &&
      await p.locator(`#review-salary-${seededEntryId}`).isVisible(),
      'Salaries section shows exact seeded earned, advance applied and net payable amounts')
    await capture(p, 'j28-employee-salaries', sizes)
    await openAndCancelReversal(
      p,
      `#review-salary-${seededEntryId}`,
      [session.fx.payroll_salary_entry.salary_number, '2,700.00'],
      'j20-salary-blocked',
      true,
      'salary_entries',
      seededEntryId
    )
    await waitWire(p, () => p.locator('#tab-employee-statement').click())
    await p.locator(`#review-payment-${seededPayId}`).waitFor()
    await openAndCancelReversal(
      p,
      `#review-payment-${seededPayId}`,
      [L.effectSalaryPayment, session.fx.payroll_salary_payment.payment_number, '2,700.00'],
      'j20-salary-payment-review',
      false,
      'salary_payments',
      seededPayId
    )
    const seededBack = p.locator(`main header a[href$="/employees#employee-${session.fx.employee.public_id}"]`)
    for (const size of sizes) {
      await p.setViewportSize(size)
      await ready(p)
      await focusedControl(p, seededBack, 'w107-seeded-back-' + size.width)
    }
    await p.setViewportSize(desktop)
    await Promise.all([
      p.waitForURL(u => local(u) && u.pathname === '/employees' && u.hash === '#employee-' + session.fx.employee.public_id),
      seededBack.click()
    ])
    await ready(p)
    check(await p.locator(`main a#employee-${session.fx.employee.public_id}`).isVisible(),
      'Employee Back returns to employees directory at the original employee row')
  })

  // Exercise validation independently from the three authorized successful saves.
  const validateEntry = async (p, gate, direction) => {
    const kind = direction ? 'check-' + direction : 'transfer'
    const keys = direction ? 'J26 W097' : 'J26 W094'
    const register = direction ? '/money/checks' : '/money/transfers'
    const route = register + '/create' + (direction ? '/' + direction : '')
    const required = direction ? 'partyId' : 'fromId'
    const field = direction ? 'number' : 'notes'
    const correction = direction ? (direction === 'incoming' ? customerId : vendorId) : cashIlsId
    const prompt = direction ? (direction === 'incoming' ? L.confirmIncoming : L.confirmOutgoing) : L.confirmTransfer
    gate.phase = 'j26_invalid'
    for (const viewport of sizes) {
      const width = viewport.width
      const name = 'j26-' + kind
      step(keys, kind + ' keyboard entry and invalid submission at ' + width)
      const before = session.counts()
      await p.setViewportSize(viewport)
      await go(p, route)
      await ready(p)
      const form = p.locator('form[data-entry-form]')
      const back = p.locator(`main a[href$="${register}"]`)
      const first = form.locator(direction ? '#check-party' : '#transfer-from')
      const retained = form.locator('#money-' + field)
      const submit = form.locator('button[type="submit"]')
      await verifyActionBar(p, submit, name)
      const errorId = direction ? 'check-party-error' : 'fromId-error'
      const error = form.locator('#' + errorId)
      const value = 'QA-' + kind + '-' + lang + '-' + width
      // Neither page opts into autofocus. Reach Back and the first field by real Tab order.
      let tabs = 0
      while (tabs < 120 && !await back.evaluate(el => el === document.activeElement)) {
        await p.keyboard.press('Tab')
        tabs++
      }
      await focusedControl(p, back, name + '-back', { keyboardOnly: true })
      await p.keyboard.press('Tab')
      await focusedControl(p, first, name + '-first', { keyboardOnly: true, frame: true })
      check(await first.inputValue() === '' && !await error.count(), 'First required selection starts blank without errors', { width, tabs })
      await retained.fill(value)
      if (direction) await focusedControl(p, form.locator('details > summary'), name + '-extra')
      await p.keyboard.press('Tab')
      await focusedControl(p, submit, name + '-submit', { keyboardOnly: true, frame: true })
      check(await submit.isEnabled() && await first.inputValue() === '', 'Incomplete draft is ready for validation')
      gate.invalidDraft = { route, direction, required, field, value }
      await waitWire(p, () => expectConfirm(p, () => p.keyboard.press('Enter'), true, prompt), 'save')
      check(gate.invalidDraft === null && here(p) === route && same(before, session.counts()),
        'One incomplete submission stayed in the form and preserved all synthetic record counts', { width })
      await error.waitFor()
      await focusedControl(p, first, name + '-invalid', { automatic: true, frame: true })
      const message = clean(await error.innerText())
      const summary = form.locator('[data-form-attention][role="alert"]')
      check(await first.getAttribute('aria-describedby') === errorId &&
        (lang === 'ar' ? message.includes('مطلوب') : message.includes('is required')) &&
        await summary.isVisible() && clean(await summary.innerText()).includes(message) &&
        await retained.inputValue() === value, 'Localized summary and linked required error preserve draft input')
      step(keys, kind + ' first-field recovery and keyboard Back at ' + width)
      await waitWire(p, () => first.selectOption(correction))
      await error.waitFor({ state: 'detached' })
      check(await first.inputValue() === correction && await first.getAttribute('aria-invalid') !== 'true' &&
        !await first.getAttribute('aria-describedby') && await retained.inputValue() === value &&
        !clean(await summary.innerText()).includes(message), 'Correction clears the first error and keeps unrelated input')
      await capture(p, name + '-corrected', [viewport], true)
      await p.keyboard.press('Shift+Tab')
      await focusedControl(p, back, name + '-cancel', { keyboardOnly: true, frame: true })
      await Promise.all([p.waitForURL(u => local(u) && u.pathname === register), p.keyboard.press('Enter')])
      await ready(p)
      await localized(p)
      check(here(p) === register && !await form.count() && !gate.blocked && !gate.runtimeErrors &&
        same(before, session.counts()), 'Back returns to the register without changing synthetic record counts', { width })
    }
  }

  // 3. Owner J26: Cash/bank transfer + incoming & outgoing cheques + direction + metadata + reversal review
  await withContext('Owner J26 transfer, incoming and outgoing cheques', 'J26 J20 W093 W094 W095 W096 W097 W098', async (p, gate) => {
    await login(p, gate)

    for (const direction of [null, 'incoming', 'outgoing']) await validateEntry(p, gate, direction)
    await p.setViewportSize(desktop)

    // J26 Part A: Transfer form validation, multi-currency FX toggle, confirm dismiss, single post, detail & reversal review
    step('J26 W094', 'Cash-to-bank transfer form validation, direction and posting')
    gate.phase = 'j26_transfer'
    const beforeTr = session.counts()
    await go(p, '/money/transfers/create')
    await ready(p)
    await capture(p, 'j26-transfer-form', sizes, true)
    await p.setViewportSize(desktop)
    await ready(p)

    await waitWire(p, () => p.locator('#transfer-from').selectOption(cashIlsId))
    await waitWire(p, () => p.locator('#transfer-to').selectOption(bankIlsId))
    check((await p.locator('form[data-entry-form]').innerText()).includes(L.sharedAmount), 'Same-currency transfer shows single shared amount field')

    // Verify USD leg exposes separate amounts & rate fields (when funds-fixtures.patch provides bank_usd)
    if (bankUsdId) {
      await waitWire(p, () => p.locator('#transfer-to').selectOption(bankUsdId))
      check(
        await p.locator('#money-toAmount').isVisible() &&
        await p.locator('#money-toRate').isVisible(),
        'Cross-currency destination bank exposes separate amount and FX rate fields'
      )
      await waitWire(p, () => p.locator('#transfer-to').selectOption(bankIlsId))
      check(await p.locator('#money-toAmount').count() === 0, 'Returning to same currency restores shared amount field')
    }

    // Verify disabled same-account option on destination selector
    check(await p.locator(`#transfer-to option[value="${cashIlsId}"]`).isDisabled(), 'Destination selector disables source account')

    await p.locator('#money-fromAmount').fill(spec.transferAmount)
    await p.locator('#money-notes').fill(spec.transferNote)

    // Dismiss wire:confirm -> zero DB writes
    await expectConfirm(p, () => p.locator('form[data-entry-form] button[type="submit"]').click(), false, L.confirmTransfer)
    check(JSON.stringify(session.counts()) === JSON.stringify(beforeTr), 'Dismissing transfer confirmation created zero DB writes')

    // Accept wire:confirm -> single balanced transfer
    gate.allowSingleSave = true
    const trNav = p.waitForURL(u => /^\/money\/transfers\/[0-7][0-9A-HJKMNP-TV-Z]{25}$/.test(u.pathname), { timeout: 20000 })
    await expectConfirm(p, () => p.locator('form[data-entry-form] button[type="submit"]').click(), true, L.confirmTransfer)
    await trNav
    await ready(p)

    createdTransferPublicId = here(p).split('/')[3]
    created.transfer = createdTransferPublicId
    const afterTr = session.counts()
    const trRec = session.transferRecord(createdTransferPublicId)
    created.postedTransfer = trRec
    check(
      afterTr.money_transfers === beforeTr.money_transfers + 1 &&
      afterTr.posting_batches === beforeTr.posting_batches + 1 &&
      afterTr.posting_lines === beforeTr.posting_lines + 2 &&
      String(trRec.from_money_account_id) === cashIlsId &&
      String(trRec.to_money_account_id) === bankIlsId &&
      exact(trRec.from_amount) === exact(spec.transferAmount) &&
      exact(trRec.to_amount) === exact(spec.transferAmount) &&
      exact(trRec.batch_debit) === exact(spec.transferAmount) &&
      exact(trRec.batch_credit) === exact(spec.transferAmount) &&
      Number(trRec.is_reversed) === 0,
      'Single balanced cash-to-bank transfer committed with correct direction'
    )
    console.log(`POSTED ${lang} transfer=${trRec.transfer_number} amount=${spec.transferAmount} balanced=true`)

    step('J26 J20 W095', 'Transfer detail direction and reversal review cancel')
    gate.phase = 'j26_transfer_review'
    const trText = await p.locator('main').innerText()
    check(
      trText.includes(trRec.transfer_number) &&
      trText.includes(spec.transferAmount + ' ILS') &&
      trText.includes(spec.bankIlsLabel) &&
      trText.includes(spec.transferNote) &&
      trText.includes(L.postedMoney),
      'Transfer detail displays metadata, direction and posted status'
    )
    await capture(p, 'j26-transfer-detail')
    await openAndCancelReversal(
      p,
      'button[wire\\:click="openReversalReview"]',
      [L.effectTransfer, trRec.transfer_number, spec.transferAmount, spec.bankIlsLabel],
      'j20-transfer-review',
      false,
      'money_transfers',
      createdTransferPublicId,
      true
    )

    // Verify transfer appears on /money/transfers index (W093)
    step('W093', 'Transfers register lists posted transfer')
    gate.phase = 'j26_index'
    await go(p, '/money/transfers')
    await ready(p)
    check(await p.locator(`a[href*="/money/transfers/${createdTransferPublicId}"]`).count() === 1, 'Transfer listed once in register')

    // J26 Part B: Incoming cheque form -> metadata, currency reset, confirm dismiss, single post, detail & cancel return confirm
    step('J26 W097', 'Incoming cheque form metadata, direction and posting')
    gate.phase = 'j26_check_incoming'
    const beforeIn = session.counts()
    await go(p, '/money/checks/create/incoming')
    await ready(p)
    const inFormText = await p.locator('form[data-entry-form]').innerText()
    check(
      inFormText.includes(L.incomingParty) &&
      inFormText.includes(L.incomingDate) &&
      await p.locator('#check-bank').count() === 0,
      'Incoming cheque form shows customer direction and omits drawn bank'
    )
    await capture(p, 'j26-check-incoming-form', sizes, true)
    await p.setViewportSize(desktop)
    await ready(p)

    await waitWire(p, () => p.locator('#check-party').selectOption(customerId))
    await p.locator('input[id^="check-allocation-"][id$="-document"]').first().waitFor()
    const inAlloc = p.locator('input[id^="check-allocation-"][id$="-document"]').first()
    await inAlloc.fill('5.00')
    await waitWire(p, () => p.locator('#check-currency').selectOption('USD'))
    check(
      (await p.locator('form[data-entry-form]').innerText()).includes(L.resetIncoming) &&
      await p.locator('#money-rate').isVisible(),
      'Incoming currency switch clears allocations and shows exchange rate'
    )
    await waitWire(p, () => p.locator('#check-currency').selectOption('ILS'))
    check(await inAlloc.inputValue() === '', 'Returned allocation remains cleared')

    const todayIn = await p.locator('#money-date').inputValue()
    const dueIn = shiftIsoDate(todayIn, 14)
    await p.locator('#money-amount').fill(spec.checkInAmount)
    await p.locator('#money-number').fill(spec.checkInNumber)
    await p.locator('#money-bankName').fill(spec.checkInBankName)
    await p.locator('#money-dueDate').fill(dueIn)
    await p.locator('form[data-entry-form] details > summary').click()
    await p.locator('#money-drawer').fill(spec.checkInDrawer)
    await p.locator('#money-notes').fill(spec.checkInNotes)

    await expectConfirm(p, () => p.locator('form[data-entry-form] button[type="submit"]').click(), false, L.confirmIncoming)
    check(JSON.stringify(session.counts()) === JSON.stringify(beforeIn), 'Dismissing incoming cheque confirm made zero DB writes')

    gate.allowSingleSave = true
    const inNav = p.waitForURL(u => /^\/money\/checks\/[0-7][0-9A-HJKMNP-TV-Z]{25}$/.test(u.pathname), { timeout: 20000 })
    await expectConfirm(p, () => p.locator('form[data-entry-form] button[type="submit"]').click(), true, L.confirmIncoming)
    await inNav
    await ready(p)

    const inPublicId = here(p).split('/')[3]
    createdCheckIn = session.checkRecord(inPublicId)
    created.checkIn = createdCheckIn
    check(
      createdCheckIn.direction === 'incoming' &&
      createdCheckIn.status === 'received' &&
      createdCheckIn.check_number === spec.checkInNumber &&
      createdCheckIn.bank_name === spec.checkInBankName &&
      createdCheckIn.drawer === spec.checkInDrawer &&
      createdCheckIn.notes === spec.checkInNotes &&
      createdCheckIn.due_date === dueIn &&
      exact(createdCheckIn.amount) === exact(spec.checkInAmount) &&
      createdCheckIn.drawn_money_account_id === null &&
      Number(createdCheckIn.customer_payment_id) > 0,
      'Incoming cheque persisted with exact direction, metadata and linked receipt'
    )
    console.log(`POSTED ${lang} check_in=${spec.checkInNumber} amount=${spec.checkInAmount} status=received`)

    step('J26 J20 W098', 'Incoming cheque detail, metadata and return cancel')
    gate.phase = 'j26_check_detail'
    const inDetailText = await p.locator('main').innerText()
    check(
      inDetailText.includes(spec.checkInNumber) &&
      inDetailText.includes(spec.checkInBankName) &&
      inDetailText.includes(spec.checkInDrawer) &&
      inDetailText.includes(spec.checkInNotes) &&
      inDetailText.includes(dueIn) &&
      inDetailText.includes(L.customerReceipt),
      'Incoming cheque detail shows direction, metadata and linked source'
    )
    await capture(p, 'j26-check-incoming-detail')
    await p.locator('details > summary', { hasText: L.otherActions }).click()
    await expectConfirm(p, () => p.locator('button[wire\\:click="recordTransition(\'return\')"]').click(), false, L.returnConfirm)
    check(session.recordStatus('checks', inPublicId, true) === 'received', 'Dismissing return confirm keeps incoming cheque received')

    // Verify linked customer payment reversal is blocked by check rule
    if (createdCheckIn.customer_payment_public_id) {
      await go(p, '/payments/' + createdCheckIn.customer_payment_public_id)
      await ready(p)
      check(await p.locator('button[wire\\:click="openReversalReview"]').count() === 0, 'Check-backed customer receipt hides standalone reversal button')
    }

    // J26 Part C: Outgoing cheque form -> direction, drawn bank required, USD reset, confirm dismiss, single post, detail & cancel return
    step('J26 W097', 'Outgoing cheque form metadata, direction and posting')
    gate.phase = 'j26_check_outgoing'
    const beforeOut = session.counts()
    await go(p, '/money/checks/create/outgoing')
    await ready(p)
    const outFormText = await p.locator('form[data-entry-form]').innerText()
    check(
      outFormText.includes(L.outgoingParty) &&
      outFormText.includes(L.outgoingDate) &&
      await p.locator('#check-bank').isVisible(),
      'Outgoing cheque form shows supplier direction and requires drawn bank'
    )
    await capture(p, 'j26-check-outgoing-form', sizes, true)
    await p.setViewportSize(desktop)
    await ready(p)

    await waitWire(p, () => p.locator('#check-party').selectOption(vendorId))
    await p.locator('input[id^="check-allocation-"][id$="-document"]').first().waitFor()
    const outAlloc=p.locator('input[id^="check-allocation-"][id$="-document"]').first()
    await p.locator('#check-bank').selectOption(bankIlsId)
    await outAlloc.fill('5.00')
    check((await p.locator('#check-bank').inputValue()) === bankIlsId && await outAlloc.inputValue() === '5.00','Selected a real bank and allocation before changing currency')
    await waitWire(p, () => p.locator('#check-currency').selectOption('USD'))
    check(
      (await p.locator('form[data-entry-form]').innerText()).includes(L.resetOutgoing) &&
      (await p.locator('#check-bank').inputValue()) === '' &&
      (await p.locator('#check-bank option').evaluateAll(options=>options.map(o=>o.value))).every(v=>v!==bankIlsId) &&
      (bankUsdId ? (await p.locator('#check-bank option').allTextContents()).some(t => t.includes(spec.bankUsdLabel)) : true),
      'Outgoing currency switch resets bank/allocations and filters banks by currency'
    )
    await waitWire(p, () => p.locator('#check-currency').selectOption('ILS'))

    const todayOut = await p.locator('#money-date').inputValue()
    const dueOut = shiftIsoDate(todayOut, 21)
    await p.locator('#money-amount').fill(spec.checkOutAmount)
    check((await p.locator('#check-bank').inputValue()) === '' && await outAlloc.inputValue() === '', 'Bank and allocation stay clear on returning to ILS')
    await p.locator('#check-bank').selectOption(bankIlsId)
    await p.locator('#money-number').fill(spec.checkOutNumber)
    await p.locator('#money-bankName').fill(spec.checkOutBankName)
    await p.locator('#money-dueDate').fill(dueOut)
    await p.locator('form[data-entry-form] details > summary').click()
    await p.locator('#money-drawer').fill(spec.checkOutDrawer)
    await p.locator('#money-notes').fill(spec.checkOutNotes)

    await expectConfirm(p, () => p.locator('form[data-entry-form] button[type="submit"]').click(), false, L.confirmOutgoing)
    check(JSON.stringify(session.counts()) === JSON.stringify(beforeOut), 'Dismissing outgoing cheque confirm made zero DB writes')

    gate.allowSingleSave = true
    const outNav = p.waitForURL(u => /^\/money\/checks\/[0-7][0-9A-HJKMNP-TV-Z]{25}$/.test(u.pathname), { timeout: 20000 })
    await expectConfirm(p, () => p.locator('form[data-entry-form] button[type="submit"]').click(), true, L.confirmOutgoing)
    await outNav
    await ready(p)

    const outPublicId = here(p).split('/')[3]
    createdCheckOut = session.checkRecord(outPublicId)
    created.checkOut = createdCheckOut
    check(
      createdCheckOut.direction === 'outgoing' &&
      createdCheckOut.status === 'issued' &&
      createdCheckOut.check_number === spec.checkOutNumber &&
      createdCheckOut.bank_name === spec.checkOutBankName &&
      createdCheckOut.drawer === spec.checkOutDrawer &&
      createdCheckOut.notes === spec.checkOutNotes &&
      createdCheckOut.due_date === dueOut &&
      exact(createdCheckOut.amount) === exact(spec.checkOutAmount) &&
      String(createdCheckOut.drawn_money_account_id) === bankIlsId &&
      Number(createdCheckOut.vendor_payment_id) > 0,
      'Outgoing cheque persisted with exact direction, drawn bank and linked vendor payment'
    )
    console.log(`POSTED ${lang} check_out=${spec.checkOutNumber} amount=${spec.checkOutAmount} status=issued`)

    step('J26 J20 W098', 'Outgoing cheque detail, metadata and return cancel')
    gate.phase = 'j26_check_detail'
    const outDetailText = await p.locator('main').innerText()
    check(
      outDetailText.includes(spec.checkOutNumber) &&
      outDetailText.includes(spec.bankIlsLabel) &&
      outDetailText.includes(spec.checkOutDrawer) &&
      outDetailText.includes(spec.checkOutNotes) &&
      outDetailText.includes(dueOut) &&
      outDetailText.includes(L.vendorPayment),
      'Outgoing cheque detail shows drawn bank, metadata and linked vendor payment'
    )
    await capture(p, 'j26-check-outgoing-detail')
    await p.locator('details > summary', { hasText: L.otherActions }).click()
    await expectConfirm(p, () => p.locator('button[wire\\:click="recordTransition(\'return\')"]').click(), false, L.returnConfirm)
    check(session.recordStatus('checks', outPublicId, true) === 'issued', 'Dismissing return confirm keeps outgoing cheque issued')

    // Verify both checks appear in /money/checks filtered by direction (W096)
    step('W096', 'Checks register distinguishes incoming and outgoing directions')
    gate.phase = 'j26_index'
    await go(p, '/money/checks?flow=incoming')
    await ready(p)
    check(
      await p.locator(`a[href*="/money/checks/${inPublicId}"]`).count() === 1 &&
      await p.locator(`a[href*="/money/checks/${outPublicId}"]`).count() === 0,
      'Incoming filter includes incoming check and excludes outgoing check'
    )
    await go(p, '/money/checks?flow=outgoing')
    await ready(p)
    check(
      await p.locator(`a[href*="/money/checks/${outPublicId}"]`).count() === 1 &&
      await p.locator(`a[href*="/money/checks/${inPublicId}"]`).count() === 0,
      'Outgoing filter includes outgoing check and excludes incoming check'
    )
  })

  // 4. J20: Seeded customer payment, vendor payment & expense standalone reversal reviews + cancel
  await withContext('Owner J20 standalone reversal reviews cancelled without mutation', 'J20', async (p, gate) => {
    await login(p, gate)
    gate.phase = 'j20_review'

    await go(p, '/payments/' + session.fx.customer_payment.public_id)
    await ready(p)
    await openAndCancelReversal(
      p,
      'button[wire\\:click="openReversalReview"]',
      [L.effectCustomer, '150.00', session.fx.sales_invoice.number],
      'j20-customer-payment-review',
      false,
      'customer_payments',
      session.fx.customer_payment.public_id,
      true
    )

    // The fixture's purchase.number stores the vendor's reference. The review displays the canonical purchase number.
    const purchaseNumber = session.sql(`SELECT purchase_number FROM purchases WHERE company_id=${session.companyId} AND public_id=${sqlStr(session.fx.purchase.public_id)}`)
    check(!!purchaseNumber && purchaseNumber!=='NULL','The allocated purchase has a canonical document number')
    await go(p, '/vendor-payments/' + session.fx.vendor_payment.public_id)
    await ready(p)
    await openAndCancelReversal(
      p,
      'button[wire\\:click="openReversalReview"]',
      [L.effectVendor, '200.00', purchaseNumber],
      'j20-vendor-review',
      false,
      'vendor_payments',
      session.fx.vendor_payment.public_id,
      true
    )

    await go(p, '/expenses/' + session.fx.expense.public_id)
    await ready(p)
    await openAndCancelReversal(
      p,
      '#expense-review',
      [L.effectExpense, '75.00'],
      'j20-expense-review',
      false,
      'expenses',
      session.fx.expense.public_id,
      true
    )
    console.log(`VERIFY ${lang} j20_reviews=cancelled_without_mutation`)
  })

  // 5. Optional non-owner and cross-company authorization checks when funds-fixtures.patch is applied
  if (session.hasFundsFixtures) {
    const auth = session.user.funds_qa

    await withContext('Restricted clerk denied payroll, transfers and checks', 'J28 J26 W093 W094 W096 W097 W104 W107 W108 W109 W110', async (p, gate) => {
      await login(p, gate, auth.restricted.email, auth.restricted.secret)
      gate.phase = 'denied'
      for (const [key, route, tokens] of [
        ['W104', '/employees', [spec.employeeName, spec.employeeDefaultSalaryFormatted, spec.employeeDefaultSalary]],
        ['W107', '/employees/' + employeeMeta.public_id, [spec.employeeName, spec.advanceAmount]],
        ['W108', '/payroll/advances/create', []],
        ['W109', '/payroll/salary-entries/create', []],
        ['W110', '/payroll/salary-payments/create', []],
        ['W093', '/money/transfers', [spec.transferNote]],
        ['W094', '/money/transfers/create', []],
        ['W096', '/money/checks', [spec.checkInNumber, spec.checkOutNumber]],
        ['W097', '/money/checks/create/incoming', []],
        ['W097', '/money/checks/create/outgoing', []],
        ...(created.transfer ? [['W095', '/money/transfers/' + created.transfer, [spec.transferNote]]] : []),
        ...(created.checkIn ? [['W098', '/money/checks/' + created.checkIn.public_id, [spec.checkInNumber, spec.checkInDrawer]]] : []),
        ...(created.checkOut ? [['W098', '/money/checks/' + created.checkOut.public_id, [spec.checkOutNumber, spec.checkOutDrawer]]] : [])
      ]) {
        step(key, 'Restricted clerk forbidden')
        await go(p, route, 403)
        if (key === 'W107') await errorShellViewports(p, 403, tokens, 'w107-restricted-403')
        else await errorShell(p, 403, tokens)
      }
    })

    await withContext('Advance-only clerk cannot view salary or statement data', 'J28 W104 W107 W108 W109 W110', async (p, gate) => {
      await login(p, gate, auth.advance_only.email, auth.advance_only.secret)
      gate.phase = 'denied'

      step('W104', 'Advance-only directory redacts salary column server-side')
      await go(p, '/employees')
      await ready(p)
      const dirText = await p.locator('main').innerText()
      check(
        await p.locator(`a#employee-${employeeMeta.public_id}`).count() === 1 &&
        !dirText.includes(spec.employeeDefaultSalaryFormatted) &&
        !dirText.includes(spec.employeeDefaultSalary) &&
        !dirText.includes('3,000.00') &&
        !dirText.includes('3000.00'),
        'Salary values redacted in employee directory'
      )

      step('J28 W107', 'Advance-only profile hides salaries and statement tabs and blocks query tampering')
      await go(p, '/employees/' + employeeMeta.public_id + '?tab=salaries')
      await ready(p)
      const advProfileText = await p.locator('main').innerText()
      check(
        await p.locator('#tab-employee-salaries').count() === 0 &&
        await p.locator('#tab-employee-statement').count() === 0 &&
        await p.locator('#tab-employee-overview').getAttribute('aria-selected') === 'true' &&
        !advProfileText.includes(spec.employeeDefaultSalaryFormatted) &&
        !advProfileText.includes(spec.employeeDefaultSalary),
        'Salary tab falls back to overview with zero salary leakage'
      )
      await go(p, '/employees/' + employeeMeta.public_id + '?tab=statement')
      await ready(p)
      check(
        await p.locator('#tab-employee-statement').count() === 0 &&
        await p.locator('#tab-employee-overview').getAttribute('aria-selected') === 'true' &&
        !await p.locator('main a[href*="/payroll/salary-entries/create"], main a[href*="/payroll/salary-payments/create"]').count(),
        'Statement tab falls back to overview and hides salary actions for advance-only actor'
      )
      const advOnlyBack = p.locator(`main header a[href$="/employees#employee-${employeeMeta.public_id}"]`)
      for (const size of sizes) {
        await p.setViewportSize(size)
        await ready(p)
        const vpText = await p.locator('main').innerText()
        check(!vpText.includes(spec.employeeDefaultSalaryFormatted) && !vpText.includes(spec.employeeDefaultSalary),
          'No salary leakage on denied employee profile viewport', { width: size.width })
        await focusedControl(p, advOnlyBack, 'w107-denied-back-' + size.width)
      }
      await p.setViewportSize(desktop)
      await capture(p, 'j28-denied-salary-view', sizes)

      step('W108', 'Advance-only clerk sees no salary or outgoing cheque option')
      await go(p, '/payroll/advances/create?employee=' + employeeMeta.public_id)
      await waitPaymentFormReady(p)
      const restrictedForm = p.locator('form[data-entry-start]')
      check(await restrictedForm.locator('#employee-advance-employee').inputValue() === String(employeeMeta.id) &&
        !await restrictedForm.locator('#employee-advance-method-check').count(),
        'Advance-only clerk can select employee without cheque authority')
      const restrictedText = await restrictedForm.innerText()
      check(![spec.employeeDefaultSalary, spec.employeeDefaultSalaryFormatted].some(value => restrictedText.includes(value)),
        'Restricted advance form omits salary values')
      await capture(p, 'j28-advance-restricted', sizes, true)
      await p.setViewportSize(desktop)

      step('W109', 'Advance-only actor denied salary entry creation')
      await go(p, '/payroll/salary-entries/create', 403)
      await errorShell(p, 403, [spec.employeeDefaultSalaryFormatted, spec.employeeDefaultSalary])
      step('W110', 'Advance-only actor denied salary payment creation')
      await go(p, '/payroll/salary-payments/create', 403)
      await errorShell(p, 403, [spec.employeeDefaultSalaryFormatted, spec.employeeDefaultSalary])
    })

    await withContext('Incoming-check-only clerk denied outgoing cheques and transfers', 'J26 W093 W096 W097 W098', async (p, gate) => {
      await login(p, gate, auth.check_incoming_only.email, auth.check_incoming_only.secret)
      gate.phase = 'denied'
      step('W096', 'Checks list hides outgoing filter and outgoing records')
      await go(p, '/money/checks')
      await ready(p)
      check(
        await p.locator('select[wire\\:model\\.live="direction"] option[value="outgoing"]').count() === 0 &&
        await p.locator('a[href*="/money/checks/create/outgoing"]').count() === 0 &&
        (created.checkOut ? !(await p.locator('main').innerText()).includes(spec.checkOutNumber) : true),
        'Outgoing check controls and rows hidden for incoming-only clerk'
      )
      step('W097', 'Incoming-only clerk denied outgoing cheque form')
      await go(p, '/money/checks/create/outgoing', 403)
      await errorShell(p, 403, [spec.checkOutNumber])
      if (created.checkOut) {
        step('W098', 'Incoming-only clerk denied outgoing cheque detail')
        await go(p, '/money/checks/' + created.checkOut.public_id, 403)
        await errorShell(p, 403, [spec.checkOutNumber, spec.checkOutDrawer])
      }
      if (created.checkIn) {
        step('J20 J26 W098', 'Incoming-only clerk can deposit but cannot undo or open the linked receipt')
        await go(p, '/money/checks/' + created.checkIn.public_id)
        await ready(p)
        await localized(p)
        check(await p.locator('#deposit-bank').isVisible() &&
          await p.locator('main button[wire\\:click="recordTransition(\'deposit\')"]').isVisible() &&
          !await p.locator('main [data-entry-form] details, main a[href*="/payments/"], main button[wire\\:click="recordTransition(\'return\')"], main button[wire\\:click="recordTransition(\'cancel\')"]').count(),
        'Unauthorized receipt link and return and cancellation controls are absent')
      }
      step('W093', 'Incoming-only clerk denied transfers register')
      await go(p, '/money/transfers', 403)
      await errorShell(p, 403, [spec.transferNote])
    })

    await withContext('Company Viewer reads the posted transfer without reversal access', 'J45 J20 J26 W095', async (p, gate) => {
      const tr = created.postedTransfer
      check(ulid.test(created.transfer) && created.transfer !== session.fx.transfer.public_id &&
        tr?.public_id === created.transfer && tr.notes === spec.transferNote && Number(tr.is_reversed) === 0 &&
        tr.reversal_posting_batch_id === null && same(session.transferRecord(created.transfer), tr),
      'Viewer target is the unchanged transfer just posted in this locale')
      const grants = session.sql(`SELECT p.name FROM users u
        JOIN company_user m ON m.user_id=u.id AND m.company_id=${session.companyId}
        JOIN model_has_roles mr ON mr.company_id=m.company_id AND mr.model_id=u.id AND mr.model_type=${sqlStr('App\\Models\\User')}
        JOIN roles r ON r.id=mr.role_id AND r.company_id=m.company_id AND r.guard_name='web'
        JOIN role_has_permissions rp ON rp.role_id=r.id JOIN permissions p ON p.id=rp.permission_id
        WHERE u.email=${sqlStr(auth.viewer.email)} AND m.status='active' AND m.is_owner=0 AND r.name='Viewer'
        AND NOT EXISTS (SELECT 1 FROM model_has_roles x WHERE x.company_id=m.company_id
          AND x.model_id=u.id AND x.model_type=mr.model_type AND x.role_id<>mr.role_id)
        AND NOT EXISTS (SELECT 1 FROM model_has_permissions x WHERE x.company_id=m.company_id
          AND x.model_id=u.id AND x.model_type=mr.model_type)`).split('\n')
      check(grants.includes('money.transfer.view') && grants.every(name => name.endsWith('.view')),
        'Active non-owner has only the company Viewer role, transfer view and no direct or write grants')
      const db = settlementEvidence(session, check, cashIlsId, bankIlsId)
      const before = session.counts()
      const journal = () => db.posting(tr.posting_batch_id, 'money_transfer', tr.id, tr.transfer_date, spec.transferAmount, 'bank', 'cash')
      const posted = journal()
      await login(p, gate, auth.viewer.email, auth.viewer.secret)
      gate.phase = 'viewer'
      await go(p, '/money/transfers/' + created.transfer)
      await ready(p)
      await localized(p)
      check(await p.locator('.app-company').first().getAttribute('title') === spec.companyName &&
        await p.locator('[aria-controls="account-options"] :text-matches("@") [title]').getAttribute('title') === auth.viewer.email,
      'Signed in as the dedicated Viewer in the posting company')
      const main = p.locator('main#app-main')
      const visibleText = async (node, text) => await node.isVisible() && clean(await node.innerText()) === text
      for (const viewport of sizes) {
        await p.setViewportSize(viewport)
        await ready(p)
        const width = viewport.width
        check(await visibleText(main.locator('h1 bdi[dir="ltr"]'), tr.transfer_number) &&
          await visibleText(main.locator('[role="status"] bdi'), L.postedMoney) &&
          await main.getByText(tr.transfer_date, { exact: true }).isVisible() &&
          await main.getByText(tr.notes, { exact: true }).isVisible(),
        'Viewer sees the same posted number, date, status and note', { width })
        const legs = main.locator('section:has(h2 > bdi)')
        check(await legs.count() === 2, 'Both transfer legs are present', { width })
        for (const [i, side] of ['from', 'to'].entries()) {
          const leg = legs.nth(i)
          const account = i === 0 ? spec.cashLabel + ' - ILS' : spec.bankIlsLabel
          check(tr[side + '_currency_code'] === 'ILS' && exact(tr[side + '_amount']) === exact(spec.transferAmount) &&
            await visibleText(leg.locator('h2'), L.transferAccounts[i] + ' ' + account) &&
            await visibleText(leg.locator('p bdi[dir="ltr"]'), spec.transferAmount + ' ILS'),
          'Viewer sees the correct account, direction, amount and currency', { width, side, amount: spec.transferAmount, currency: 'ILS' })
        }
        check(!await p.locator('[wire\\:click*="openReversalReview"], [wire\\:submit*="confirmReversalReview"], #review-reason').count() &&
          !await main.getByText(L.reverseTransfer, { exact: true }).count() &&
          !await main.getByText(L.confirmReversalBtn, { exact: true }).count() &&
          !await main.locator('a[href*="/money/transfers/create"], [role="dialog"][aria-modal="true"]:visible').count(),
        'Viewer has no reversal trigger, review form, confirmation or create action', { width })
        await capture(p, 'j45-viewer-transfer', [viewport])
      }
      await go(p, '/money/transfers/create', 403)
      await errorShell(p, 403, [tr.transfer_number, tr.notes])
      db.delta(before)
      check(!gate.blocked && !gate.runtimeErrors && same(session.transferRecord(created.transfer), tr) && same(journal(), posted),
        'Viewer made no submission and left the original posted transfer and exact journal lines unchanged')
      viewedBatch = posted
    })

    await withContext('Cross-company owner gets 404 on primary funds and payroll records', 'J28 J26 W095 W098 W107', async (p, gate) => {
      await login(p, gate, auth.foreign_owner.email, auth.foreign_owner.secret)
      gate.phase = 'denied'
      for (const [key, route, tokens] of [
        ['W107', '/employees/' + employeeMeta.public_id, [spec.employeeName, spec.advanceNote]],
        ['W095', '/money/transfers/' + (created.transfer || session.fx.transfer.public_id), [spec.transferNote]],
        ...(created.checkIn ? [['W098', '/money/checks/' + created.checkIn.public_id, [spec.checkInNumber, spec.checkInDrawer]]] : []),
        ...(created.checkOut ? [['W098', '/money/checks/' + created.checkOut.public_id, [spec.checkOutNumber, spec.checkOutDrawer]]] : [])
      ]) {
        step(key, 'Cross-company owner gets 404')
        await go(p, route, 404)
        if (key === 'W107') await errorShellViewports(p, 404, tokens, 'w107-foreign-404')
        else await errorShell(p, 404, tokens)
      }
    })

    // 6. No financial action in a review or restricted session. Re-authenticate
    // only after every prerequisite, including both cross-company denials.
    let completed = false
    await withContext('Fresh owner confirms transfer reversal and cheque lifecycle', 'J45 J20 J26 W095 W098', async (p, gate) => {
      await settle(p, gate)
      completed = true
      await probeRegisters(p, gate)
    })
    for (const key of ['W093', 'W096', 'W104']) {
      for (const { width } of sizes) {
        if (!registerVisits.has(key + '-' + width)) end(key, 'OPEN', width + 'px register round trip incomplete')
      }
    }
    if (!completed || output.runs.at(-1).blocked || output.runs.at(-1).runtimeErrors) {
      end('J45 J20 J26 W095 W098', 'FAIL', 'Settlement extension did not complete cleanly. See the last recorded stage.')
    } else {
      end('J45', 'PASS', 'The company Viewer saw both posted ILS legs without reversal access. The owner opened the same transfer review, typed the reason and confirmed by keyboard. The exact linked inverse and both account histories were verified.')
      end('J26', 'PASS', 'Web transfer and cheque forms, direction, metadata, currency changes, confirmation dismissal, single posting and denials. ILS deposit, early clearance recovery, clearance, cleared return and outgoing cancellation verified in the UI and ledger.')
      end('J20', 'PASS', 'Reviewed and cancelled advance, blocked salary, salary payment, transfer, customer and vendor payments and expense. Confirmed only the new transfer reversal and cheque corrections, including original history and inverse movements.')
    }
    // Scope of a passing probe is narrower than the open release review.
    for (const key of ['W108', 'W109', 'W110']) {
      output[key].reviewStatus = 'OPEN'
      output[key].unverified = 'Additional payroll posts, mobile operating system keyboard, and real merchant usage'
    }
    end('J28', 'PASS', 'Web only. Covers authorized advance post, salary allocation preview (excess rejected, exact due, USD isolation), statement, advance reversal review cancel, and denied salary/statement views.')
    for (const key of ['W093', 'W094', 'W095', 'W096', 'W097', 'W098', 'W104', 'W107', 'W108', 'W109', 'W110']) {
      end(key, 'PASS')
    }
  } else {
    end('J45', 'PARTIAL', 'Apply funds-fixtures.patch to verify the company Viewer and keyboard-only owner confirmation.')
    end('J28', 'PARTIAL', 'Owner path verified. Apply funds-fixtures.patch to verify advance-only, restricted, and cross-company denied views.')
    end('J26', 'PARTIAL', 'Owner path verified. Apply funds-fixtures.patch to verify USD bank FX toggle and incoming-only/restricted/cross-company denials.')
    end('J20', 'PARTIAL', 'Covers StandaloneReversalReview modal + cancel without executing reversals. Invoice/purchase/return void modals remain separate.')
    for (const key of ['W093', 'W094', 'W095', 'W096', 'W097', 'W098', 'W104', 'W107', 'W108', 'W109', 'W110']) {
      end(key, 'PARTIAL', 'Apply funds-fixtures.patch for scoped non-owner and cross-company denials.')
    }
  }
}

async function main() {
  process.umask(0o077)
  process.chdir(__dirname)
  must(process.argv.length === 3 && process.argv[2] === 'funds-final')
  const outDir = 'funds-final'
  fs.mkdirSync(outDir, { mode: 0o700 })

  const candidate = process.env.CANDIDATE || ''
  const validCandidate = sha40.test(candidate) ? candidate : null
  const results = {
    candidate: validCandidate,
    scope: 'Web only — J28 payroll advance/preview/denials, J26 transfer and cheque lifecycle, J20 review, dismissal and transfer reversal, J45 Viewer access and keyboard confirmation',
    desktop,
    mobile,
    sizes,
    theme: 'light',
    deviceScaleFactor: 1,
    timezone: 'Asia/Hebron',
    motion: 'reduce',
    fundsFixturesApplied: false,
    limitations: [
      'Register return checks cover filtered row anchors and non-default page size. The disposable fixture does not establish second-page navigation.',
      'Confirmed standalone reversal is limited to the run-created ILS transfer. Seeded payments, expense and payroll corrections are review and cancel only.',
      'Cheque execution covers an incoming ILS deposit, due-date clearance and subsequent return, and cancellation of an issued outgoing ILS cheque. Foreign currency settlement, outgoing clearance, stale-tab and network replay are outside this probe.',
      'Invoice, purchase, sales-return, and purchase-return void modals (showVoidModal) are separate from StandaloneReversalReview and remain open for J20.',
      'Salary payment preview checks partial allocation, excess recovery and currency and employee resets without posting.',
      'Cheque document allocation clearing on currency switch is tested. The synthetic cheques are initially unallocated and their linked payments are reversed through the cheque actions.'
    ],
    safety: 'Synthetic disposable ReleaseUi data only. No real payments, credentials, emails, raw tokens, URLs, or local paths exported.',
    locales: {},
    executedWithoutErrors: false
  }
  for (const lang of ['ar', 'en']) {
    const row = results.locales[lang] = { direction: lang === 'ar' ? 'rtl' : 'ltr', runs: [], frames: {} }
    for (const key of ids) row[key] = { status: 'NOT_RUN', assertions: [], screenshots: [], exceptions: [] }
  }
  const flush = () => {
    const payload = JSON.stringify(results, null, 2) + '\n'
    must(!secretScan.test(payload))
    fs.writeFileSync(path.join(outDir, 'results.json'), payload, { mode: 0o600 })
  }
  flush()

  let browser
  try {
    must(validCandidate !== null)
    const session = loadSession()
    results.fundsFixturesApplied = session.hasFundsFixtures
    const auditFn = require('./checks/audit.cjs')
    browser = await require('./browser.cjs')()
    for (const lang of ['ar', 'en']) {
      await runLocale(browser, session, auditFn, lang, outDir, results, flush)
    }
    const allRows = Object.values(results.locales).flatMap(l => ids.map(id => l[id]))
    results.totals = {
      assertions: allRows.reduce((acc, r) => acc + r.assertions.length, 0),
      failures: allRows.filter(r => r.status === 'FAIL').length,
      open: allRows.filter(r => r.status === 'OPEN').length,
      unrun: allRows.filter(r => r.status === 'NOT_RUN').length,
      partial: allRows.filter(r => r.status === 'PARTIAL').length
    }
    results.executedWithoutErrors = !results.totals.failures && !results.totals.open && !results.totals.unrun && !results.totals.partial &&
      Object.values(results.locales).every(l => l.runs.every(r => !r.blocked && !r.runtimeErrors))
  } catch (err) {
    const line = Array.from((err.stack || '').matchAll(/funds\.cjs:(\d+):/g), x => Number(x[1])).filter(x => x > 320)[0] || null
    results.stopped = { reason: 'Candidate, disposable session, or runtime verification failed', line }
    console.log(`WARNING stopped line=${line ?? 0}`)
  } finally {
    if (browser) await browser.close().catch(() => {})
    flush()
  }
  if (!results.executedWithoutErrors) process.exitCode = 1
}

main().catch(() => { process.exitCode = 1 })
