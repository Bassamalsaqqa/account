import { check, validStatement } from './protocol.js';

const versions = { protocol_version: 1, statement_version: 1 };
const cents = value => BigInt(value.replace('.', ''));
const online = () => globalThis.navigator?.onLine !== false;

function checkScope(card, config) {
    check(card.company.id === config.company && card.actor.id === config.actor
        && card.company.id !== card.actor.id, 'DENIED_WITHOUT_DATA');
}

function checkPage({ card, started, time, shopDate }, request, config) {
    check(validStatement(card, 'Statement'));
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
    if (!validStatement(form.party_code, 'PartyCode')) return 'party_code';
    if (!validStatement(form.currency, 'Currency')) return 'currency';
    if (!validStatement(form.from, 'BusinessDate') || form.from > today) return 'from';
    if (!validStatement(form.to, 'BusinessDate') || form.to > today || form.from > form.to
        || Date.parse(form.to) - Date.parse(form.from) >= 366 * 86400000) return 'to';
    return '';
}

export function statementControls(config, call, active) {
    let scope;
    const inScope = () => scope?.company === config.company && scope?.actor === config.actor;
    const enabled = () => config.enabled && config.profiles && config.statements === true && online();
    return {
        statementMetrics: [], statementDate: '', statementForm: null, statementPage: null, statementProblem: '',
        clearStatementPage() {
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
            if (!enabled()) return;
            let result;
            try {
                result = await call(token, 'statements/capabilities', { ...versions });
            } catch (error) {
                // A validated optional denial leaves unrelated commands available.
                if (error.message === 'DENIED_WITHOUT_DATA' && error.status !== 403) throw error;
                return;
            }
            if (!active(token) || !enabled()) return;
            const { card, shopDate } = result;
            if (!validStatement(card, 'Capabilities') || !validStatement(shopDate, 'BusinessDate')) return;
            checkScope(card, config);
            scope = { company: card.company.id, actor: card.actor.id };
            this.statementMetrics = card.metrics;
            this.statementDate = shopDate;
        },
        chooseStatement(metric) {
            if (!enabled() || this.busy || this.phase !== 'idle' || this.workAction || this.preview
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
            if (this.busy || this.phase !== 'statement' || ![-1, 0, 1].includes(direction)) return;
            const form = this.statementForm;
            if (!enabled() || !inScope() || !this.statementMetrics.includes(form.metric)) return this.invalidate();
            const previous = this.statementPage;
            if (direction && (!previous || Object.entries(form).some(([key, value]) => previous[key] !== value)
                || (direction < 0 ? previous.page === 1 : previous.page * 5 >= previous.total))) return;
            this.clearStatementPage();
            this.statementProblem = problem(form, this.statementDate);
            if (this.statementProblem) {
                this.$nextTick?.(() => this.$refs[this.statementProblem]?.focus());
                return;
            }
            return this.run('statementRead', async token => {
                const request = { ...versions, ...form, request_key: crypto.randomUUID(),
                    party_id: direction ? previous.party.id : null, page: direction ? previous.page + direction : 1 };
                check(validStatement(request, 'ReadRequest'));
                try {
                    const result = await call(token, 'statements/read', request);
                    if (!active(token)) return;
                    if (this.phase !== 'statement' || !this.statementForm) return;
                    check(enabled() && inScope() && this.statementMetrics.includes(request.metric), 'DENIED_WITHOUT_DATA');
                    checkPage(result, request, config);
                    if (this.phase !== 'statement' || Object.keys(form).some(key => this.statementForm[key] !== request[key])) return;
                    this.statementDate = result.shopDate;
                    this.statementPage = result.card;
                    this.$nextTick?.(() => this.$refs.statementResult?.focus());
                } catch (error) {
                    if (!active(token) || this.phase !== 'statement') return;
                    if (['NOT_FOUND', 'UNSUPPORTED_VERSION'].includes(error.message)) this.resetStatements();
                    this.focusResult();
                    if (['INVALID_REQUEST', 'CANNOT_PREPARE'].includes(error.message)) throw Error('statement_unavailable');
                    throw error;
                }
            });
        },
    };
}
