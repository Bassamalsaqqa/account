import { aliasControls } from './aliases.js';
import { sharingControls } from './sharing.js';
import { payrollEnabled } from './record-payroll.js';
import { checkMatches, checkPayroll, payroll, staffText, staffVersions } from './staff-reports.js';
import { check, validStaffReport, validStatement } from './protocol.js';

const versions = { protocol_version: 1, statement_version: 1 };
const cents = value => BigInt(value.replace('.', ''));
const online = () => globalThis.navigator?.onLine !== false;

function checkScope(card, config) {
    check(card.company.id === config.company && card.actor.id === config.actor
        && card.company.id !== card.actor.id, 'DENIED_WITHOUT_DATA');
}

function checkPage({ card, started, time, shopDate }, request, config, expectedLabel) {
    const staff = request.metric === payroll;
    check((staff ? validStaffReport : validStatement)(card, 'Statement'));
    checkScope(card, config);
    check(![config.actor, config.company].includes(card.party.id)
        && Object.entries(request).every(([key, value]) => key === 'party_id'
            ? value === null || card.party.id === value : card[key] === value));
    check(validStatement(shopDate, 'BusinessDate') && started <= card.as_of && card.as_of <= time
        && card.timezone === config.timezone && card.to <= shopDate);
    const day = new Intl.DateTimeFormat('en', { timeZone: card.timezone, calendar: 'gregory',
        numberingSystem: 'latn', year: 'numeric', month: '2-digit', day: '2-digit' });
    const date = Object.fromEntries(day.formatToParts(new Date(card.as_of)).map(part => [part.type, part.value]));
    check(card.to <= [date.year, date.month, date.day].join('-'));

    const { summary, rows, total } = card;
    const offset = (card.page - 1) * 5;
    check(rows.length === Math.max(0, Math.min(5, total - offset)));
    if (staff) return checkPayroll(card, expectedLabel);
    if (summary === null) return check(total === 0);

    const sign = card.metric === 'customers.statement' ? 1n : -1n;
    const opening = cents(summary.opening), closing = cents(summary.closing);
    const debits = cents(summary.debits), credits = cents(summary.credits);
    check(closing === opening + sign * (debits - credits));
    let debit = 0n, credit = 0n, previousDate = card.from;
    // A later page has its own ledger read. Infer its starting balance from
    // the first row, never from a previously displayed page.
    let balance = offset === 0 ? opening : null;
    let carried = 0n;
    for (const row of rows) {
        check(previousDate <= row.date && row.date <= card.to);
        previousDate = row.date;
        const dr = cents(row.debit), cr = cents(row.credit);
        debit += dr;
        credit += cr;
        const change = sign * (dr - cr);
        if (balance === null) {
            balance = cents(row.balance) - change;
            carried = sign * (balance - opening);
        }
        balance += change;
        check(balance === cents(row.balance));
    }
    check(debit <= debits && credit <= credits && carried <= debits - debit && carried >= credit - credits);
    if (rows.length === total) check(debit === debits && credit === credits);
    if (offset + rows.length === total && balance !== null) check(balance === closing);
}

function problem(form, today) {
    if (form.metric === payroll) {
        if (!staffText(form.party_code, 'EmployeeCode')) return 'party_code';
    } else if (!validStatement(form.party_code, 'PartyCode')) return 'party_code';
    if (!validStatement(form.currency, 'Currency')) return 'currency';
    if (!validStatement(form.from, 'BusinessDate') || form.from > today) return 'from';
    if (!validStatement(form.to, 'BusinessDate') || form.to > today || form.from > form.to
        || Date.parse(form.to) - Date.parse(form.from) >= 366 * 86400000) return 'to';
    return '';
}

export function statementControls(config, call, active, now, sharingStore, root) {
    let scope, revision = 0;
    const inScope = () => scope?.company === config.company && scope?.actor === config.actor;
    const enabled = metric => config.enabled && config.profiles && config.statements === true && online()
        && (metric !== payroll || config.staffReports === true);
    const granted = (ui, metric) => enabled(metric) && inScope() && ui.statementMetrics.includes(metric);
    return {
        ...aliasControls(config, call, active, granted),
        ...sharingControls(config, call, active, now, granted, sharingStore, root, checkPage),
        sharingStatement: false, customerPrompt: '', customerConversation: false,
        async previousCustomerStatement(line, current) {
            const form = this.statementForm;
            if (form?.metric !== 'customers.statement' || !line.accountCode || !inScope()) return;
            // A workspace may have been open across midnight in the shop's time zone.
            let ready = false;
            await this.run('statementRead', async token => {
                const { card, shopDate } = await call(token, 'statements/capabilities', { ...versions });
                check(validStatement(card, 'Capabilities') && validStatement(shopDate, 'BusinessDate'));
                checkScope(card, config);
                check(card.metrics.includes('customers.statement'), 'DENIED_WITHOUT_DATA');
                this.statementDate = shopDate;
                ready = true;
            });
            if (!ready || this.statementForm !== form || !inScope()) return;
            if (!current()) {
                this.leaveStatement();
                this.error = 'share_guidance';
                return;
            }
            const end = new Date(this.statementDate.slice(0, 8) + '01T00:00:00Z');
            end.setUTCDate(0);
            form.to = end.toISOString().slice(0, 10);
            form.from = form.to.slice(0, 8) + '01';
            form.currency = line.answer.currency;
            form.party_code = line.accountCode;
            this.aliasChoice = { ...line.answer.record, code: line.accountCode };
            this.sharingStatement = this.customerConversation = true;
            await this.readStatement();
            if (this.statementPage && this.sharingStatement) await this.discoverSharing();
        },
        async reviseStatement() {
            if (this.busy || !this.customerConversation || !granted(this, 'customers.statement')
                || this.phase !== 'statement' || this.statementForm?.metric !== 'customers.statement') return;
            const text = this.customerPrompt.trim().replace(/[.!؟]+$/u, '');
            const correction = /^(?:لا\s+(?:استنى|استنا)[،,]?\s+)?قصدي\s+(.+)$/u.exec(text);
            const only = /^(?:خلص )?(?:بس )?(?:ورجيني|فرجيني|اعرض) الكشف(?: بدون ما (?:تبعته|ترسله|تبعثه))?$/u.test(text);
            if (!correction && !only) {
                this.error = 'share_guidance';
                return;
            }
            const form = this.statementForm;
            if (this.sharingReview) {
                await this.cancelSharing();
                if (this.sharingOutcome !== 'not_simulated') return;
            }
            if (this.sharingPending || this.sharingDamaged || this.sharingOutcome === 'simulated'
                || this.statementForm !== form || !inScope()) return;
            this.customerPrompt = '';
            this.sharingStatement = false;
            if (correction) {
                this.clearStatementPage(true);
                form.party_code = '';
                if (this.canUseAlias()) {
                    this.aliasInput = correction[1];
                    return this.aliasAction('lookup');
                }
                this.statementProblem = 'party_code';
                this.$nextTick?.(() => this.$refs.party_code?.focus());
                return;
            }
            if (!this.statementPage) return this.readStatement();
            this.error = '';
        },
        statementReviewUrl() {
            const page = this.statementPage;
            if (!this.sharingStatement || this.busy || this.phase !== 'statement' || !config.statementReview
                || page?.metric !== 'customers.statement' || !granted(this, page.metric)
                || page.company.id !== config.company || page.actor.id !== config.actor
                || !this.statementForm || Object.entries(this.statementForm).some(([key, value]) => page[key] !== value)) return '';
            return config.statementReview.replace('RECORD_ID', encodeURIComponent(page.party.id))
                + '?' + new URLSearchParams({ from: page.from, to: page.to });
        },
        statementMetrics: [], statementDate: '', statementForm: null, statementPage: null, statementProblem: '',
        advanceName: '', staffSearching: false, staffQuery: '', staffResults: null, staffChoice: null,
        clearStatementPage(codeChanged = false) {
            this.clearAlias();
            if (codeChanged) this.aliasChoice = null;
            this.clearSharing();
            revision++;
            this.staffResults = null;
            if (codeChanged) this.staffChoice = null;
            this.statementPage = null;
            this.statementProblem = this.error = '';
        },
        leaveStatement() {
            if (this.busy) return;
            const metric = this.statementForm?.metric;
            this.resetStatementForm();
            this.error = '';
            this.$nextTick?.(() => {
                const button = this.$refs?.[metric] ?? this.$root?.querySelector('[data-assistant-task="' + metric + '"]');
                button?.focus();
            });
        },
        resetStatementForm() {
            this.customerPrompt = '';
            this.customerConversation = false;
            this.clearAlias();
            this.aliasChoice = null;
            this.clearSharing(true);
            revision++;
            this.sharingStatement = false;
            this.advanceName = '';
            this.staffSearching = false;
            this.staffQuery = '';
            this.staffResults = this.staffChoice = null;
            this.statementForm = this.statementPage = null;
            this.statementProblem = '';
            if (this.phase === 'statement') this.phase = 'idle';
        },
        resetStatements() {
            scope = null;
            this.resetStatementForm();
            this.statementMetrics = [];
            this.statementDate = '';
        },
        async loadStatements(token) {
            for (const staff of [false, true]) {
                const metric = staff ? payroll : null;
                if (!active(token) || !enabled(metric)) return;
                let result;
                try {
                    result = await call(token, staff ? 'staff_reports/capabilities' : 'statements/capabilities',
                        staff ? { ...staffVersions } : { ...versions });
                } catch (error) {
                    // A validated optional denial leaves unrelated commands available.
                    if (error.message === 'DENIED_WITHOUT_DATA' && error.status !== 403) throw error;
                    continue;
                }
                if (!active(token) || !enabled(metric)) return;
                const { card, shopDate } = result;
                if (!(staff ? validStaffReport : validStatement)(card, 'Capabilities')
                    || !validStatement(shopDate, 'BusinessDate')) continue;
                checkScope(card, config);
                if (scope) check(inScope(), 'DENIED_WITHOUT_DATA');
                scope = { company: card.company.id, actor: card.actor.id };
                this.statementMetrics = [...this.statementMetrics, ...card.metrics];
                this.statementDate = shopDate;
            }
        },
        toggleStaffSearch() {
            if (this.busy || this.phase !== 'statement' || this.statementForm.metric !== payroll) return;
            if (!granted(this, payroll)) return this.invalidate();
            this.clearStatementPage(true);
            this.statementForm.party_code = this.staffQuery = '';
            this.staffSearching = !this.staffSearching;
            this.$nextTick?.(() => this.$refs[this.staffSearching ? 'staffQuery' : 'party_code']?.focus());
        },
        canSearchAdvance() {
            return !!this.advanceName && this.phase === 'recordEdit' && !this.recordParent
                && this.recordAction === 'employee.advance' && this.recordActions.includes(this.recordAction)
                && payrollEnabled(config) && granted(this, payroll) && staffText(this.advanceName, 'Query');
        },
        searchAdvance() {
            if (this.busy || !this.canSearchAdvance()) return;
            return this.searchStaff(true);
        },
        searchStaff(advance = false) {
            // Both clearStatementPage and run reset the shared error. Keep
            // rejected record input blocked until the operator corrects it.
            if (advance && this.recordProblem) return this.focusRecordField();
            if (this.busy || (advance ? !this.canSearchAdvance()
                : !this.staffSearching || this.statementForm?.metric !== payroll || this.phase !== 'statement')) return;
            if (!granted(this, payroll)) return this.invalidate();
            this.clearStatementPage(true);
            const query = advance ? this.advanceName : this.staffQuery;
            if (!staffText(query, 'Query')) {
                this.statementProblem = 'staffQuery';
                this.$nextTick?.(() => this.$refs.staffQuery?.focus());
                return;
            }
            const current = revision;
            return this.run('staffSearch', async token => {
                const request = { ...staffVersions, request_key: crypto.randomUUID(), query };
                check(validStaffReport(request, 'SearchRequest'));
                try {
                    const { card, shopDate } = await call(token, 'staff_reports/search', request);
                    if (!active(token) || current !== revision) return;
                    if (advance ? !this.canSearchAdvance() || this.advanceName !== query
                        : this.staffQuery !== query || !this.staffSearching || this.phase !== 'statement'
                            || this.statementForm?.metric !== payroll) return;
                    check(granted(this, payroll), 'DENIED_WITHOUT_DATA');
                    checkMatches(card, request, config);
                    checkScope(card, config);
                    check(validStatement(shopDate, 'BusinessDate'));
                    this.statementDate = shopDate;
                    this.staffResults = card;
                    this.$nextTick?.(() => this.$refs.staffResults?.focus());
                } catch (error) {
                    if (!active(token) || current !== revision) return;
                    this.focusResult();
                    throw error;
                }
            });
        },
        chooseStaff(id) {
            if (this.phase === 'recordEdit') {
                if (this.busy || !this.canSearchAdvance() || this.staffResults?.query !== this.advanceName) return;
                const match = this.staffResults.matches.find(item => item.id === id);
                if (!match) return;
                this.recordForm.employee_code = match.code;
                this.staffResults = null;
                if (this.recordProblem === 'employee_code') this.clearRecordProblem('employee_code');
                if (this.recordProblem) return this.focusRecordField();
                this.$nextTick?.(() => this.$refs.recordFields?.querySelector('[data-record-field="account"]')?.focus());
                return;
            }
            if (this.busy || !this.staffSearching || this.phase !== 'statement' || !this.staffResults
                || this.staffResults.query !== this.staffQuery) return;
            if (!granted(this, payroll)) return this.invalidate();
            const match = this.staffResults.matches.find(item => item.id === id);
            if (!match) return;
            this.toggleStaffSearch();
            this.staffChoice = match;
            this.statementForm.party_code = match.code;
        },
        chooseStatement(metric) {
            if (!enabled(metric) || this.busy || this.phase !== 'idle' || this.workAction || this.preview
                || this.message.trim() || this.media.file || this.media.loading || this.media.recording
                || !this.statementMetrics.includes(metric)) return;
            if (!inScope()) return this.invalidate();
            this.clearStatementPage();
            this.notice = '';
            this.statementForm = { metric, party_code: '', currency: config.baseCurrency,
                from: this.statementDate.slice(0, 8) + '01', to: this.statementDate };
            this.phase = 'statement';
            this.$nextTick?.(() => this.$refs.party_code?.focus());
        },
        readStatement(direction = 0) {
            if (this.busy || this.staffSearching || this.phase !== 'statement' || ![-1, 0, 1].includes(direction)) return;
            const form = this.statementForm;
            if (!granted(this, form.metric)) return this.invalidate();
            const staff = form.metric === payroll;
            const choice = staff ? this.staffChoice : form.metric === 'customers.statement' ? this.aliasChoice : null;
            if (choice && choice.code !== form.party_code) return this.invalidate();
            const previous = this.statementPage;
            if (direction && (!previous || Object.entries(form).some(([key, value]) => previous[key] !== value)
                || (direction < 0 ? previous.page === 1 : previous.page * 5 >= previous.total))) return;
            this.clearStatementPage();
            this.statementProblem = problem(form, this.statementDate);
            if (this.statementProblem) {
                this.$nextTick?.(() => this.$refs[this.statementProblem]?.focus());
                return;
            }
            const current = revision;
            return this.run('statementRead', async token => {
                const request = { ...(staff ? staffVersions : versions), ...form, request_key: crypto.randomUUID(),
                    party_id: direction ? previous.party.id : choice?.id ?? null, page: direction ? previous.page + direction : 1 };
                check((staff ? validStaffReport : validStatement)(request, 'ReadRequest'));
                try {
                    const result = await call(token, staff ? 'staff_reports/read' : 'statements/read', request);
                    if (!active(token) || current !== revision) return;
                    if (this.phase !== 'statement' || !this.statementForm) return;
                    check(granted(this, request.metric), 'DENIED_WITHOUT_DATA');
                    if (this.aliasChoice) check(result.card.party.label === choice.label, 'statement_unavailable');
                    checkPage(result, request, config, direction ? previous.party.label : choice?.label);
                    if (this.phase !== 'statement' || Object.keys(form).some(key => this.statementForm[key] !== request[key])) return;
                    // A typed code becomes a bound selection as soon as its first page is verified.
                    if (staff) this.staffChoice = { ...result.card.party, code: request.party_code };
                    this.statementDate = result.shopDate;
                    this.statementPage = result.card;
                    this.$nextTick?.(() => this.$refs.statementResult?.focus());
                } catch (error) {
                    if (!active(token) || current !== revision || this.phase !== 'statement') return;
                    if (choice && !['RATE_LIMITED', 'UNAVAILABLE'].includes(error.message)) {
                        // Never retry a rejected selection as an unbound exact-code lookup.
                        if (staff) this.staffChoice = null;
                        else this.aliasChoice = null;
                        this.statementForm.party_code = '';
                    }
                    if (['NOT_FOUND', 'UNSUPPORTED_VERSION'].includes(error.message)) this.resetStatements();
                    this.focusResult();
                    if (['INVALID_REQUEST', 'CANNOT_PREPARE'].includes(error.message)) throw Error('statement_unavailable');
                    throw error;
                }
            });
        },
    };
}
