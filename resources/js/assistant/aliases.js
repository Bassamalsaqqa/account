import { check } from './protocol.js';

const customer = 'customers.statement';
const kinds = { lookup: 'alias_lookup', remember: 'alias_saved', forget: 'alias_forgotten' };
const clean = value => value.trim().normalize('NFC');
const valid = value => [...value].length <= 48 && /^(?!.*[\u034F\u115F\u1160\u3164\uFFA0\u180B-\u180D\u180F\uFE00-\uFE0F\u{E0100}-\u{E01EF}])\p{L}[\p{L}\p{M}\p{Nd}]*(?:[ -][\p{L}\p{Nd}][\p{L}\p{M}\p{Nd}]*)*$/u.test(value);
const memory = ui => ui.profile?.consent.find(item => item.purpose === 'memory' && item.allowed)?.revision;

export function forgetCommand(text) {
    const match = /^(?:forget\b|انس[َ]?)(?=\s|$)\s*(.*)$/isu.exec(text.trim());
    if (!match) return null;
    if (/^(?:this shortcut|هالاختصار)$/iu.test(match[1])) return { current: true };
    return { nickname: clean(/^(?:shortcut|اختصار)\s+(.+)$/iu.exec(match[1])?.[1] ?? '') };
}

export function aliasControls(config, call, active, granted) {
    let generation = 0;
    let pendingSave;
    const scoped = card => card.company.id === config.company && card.actor.id === config.actor;
    return {
        aliasMode: null, aliasInput: '', aliasResult: null, aliasStatus: '', aliasChoice: null,
        canUseAlias() {
            return this.aliasMode === '1' && !!memory(this) && this.phase === 'statement'
                && this.statementForm?.metric === customer && granted(this, customer);
        },
        clearAlias(clearInput = true) {
            generation++;
            this.aliasResult = null;
            this.aliasStatus = '';
            if (clearInput) {
                pendingSave = null;
                this.aliasInput = '';
            }
        },
        handleForget(command) {
            const previous = this.aliasResult?.nickname === clean(this.aliasInput) ? this.aliasResult : null;
            this.message = '';
            if (!this.aliasMode || !this.canManage) {
                this.error = 'alias_guidance';
                return;
            }
            if (this.$refs?.aliasPrivacy) this.$refs.aliasPrivacy.open = true;
            this.clearAlias();
            this.aliasInput = command.current ? previous?.nickname ?? '' : command.nickname;
            this.$nextTick?.(() => this.$refs.aliasInput?.focus());
            if (!this.aliasInput) {
                this.aliasStatus = 'specify';
                return;
            }
            return this.aliasAction('lookup', command.current ? previous : null);
        },
        aliasAction(action, expected = null) {
            if (this.busy || !this.aliasMode || !['lookup', 'remember', 'select', 'forget'].includes(action)) return;
            if (!this.profile || !scoped(this.profile)) return this.invalidate();
            const privacy = this.canManage;
            const page = this.statementPage;
            const result = this.aliasResult;
            const nickname = clean(this.aliasInput);
            const selecting = action === 'select';
            const verb = selecting ? 'lookup' : action;
            if (!privacy && !this.canUseAlias()) return;
            if (privacy && !['lookup', 'forget'].includes(action)) return;
            if (!privacy && !!page !== (action === 'remember')) return;
            if (!privacy && action === 'forget' && this.aliasStatus !== 'inactive') return;
            if (selecting && !result?.match) return;
            if ((selecting || action === 'forget') && (!result?.revision || result.nickname !== nickname)) return;
            const fields = {};
            if (action === 'remember') {
                if (!scoped(page) || Object.entries(this.statementForm).some(([key, value]) => page[key] !== value)) return;
                Object.assign(fields, { party_code: page.party_code, party_id: page.party.id, party_label: page.party.label, memory_revision: memory(this) });
            }
            if (action === 'forget') fields.revision = result.revision;
            this.clearAlias(false);
            if (!valid(nickname)) {
                this.aliasStatus = 'invalid';
                this.$nextTick?.(() => this.$refs.aliasInput?.focus());
                return;
            }
            const current = generation;
            const codeField = selecting ? this.$refs?.party_code : null;
            return this.run('alias', async token => {
                const body = { protocol_version: 1, alias_version: 1, request_key: crypto.randomUUID(), nickname, ...fields };
                // Retry an uncertain save with its original key only for the identical statement and consent.
                if (verb === 'remember') {
                    const payload = JSON.stringify([nickname, fields]);
                    if (pendingSave?.payload === payload) body.request_key = pendingSave.key;
                    pendingSave = { payload, key: body.request_key };
                }
                let response;
                try {
                    response = await call(token, 'aliases/' + verb, body);
                } catch (error) {
                    if (verb === 'remember' && active(token) && generation === current
                        && error.status >= 400 && error.status < 500) {
                        pendingSave = null;
                        if (error.status !== 409 || error.message !== 'CONFLICT') throw error;
                        this.aliasStatus = 'collision';
                        this.$nextTick?.(() => this.$refs.aliasInput?.focus());
                        return;
                    }
                    throw error;
                }
                const { card, time } = response;
                if (!active(token) || generation !== current || nickname !== clean(this.aliasInput)) return;
                check(scoped(card), 'DENIED_WITHOUT_DATA');
                check(card.kind === kinds[verb] && card.request_key === body.request_key);
                if (!privacy && !this.canUseAlias()) return;
                if (verb !== 'lookup') {
                    pendingSave = null;
                    this.aliasInput = '';
                    this.aliasStatus = verb === 'remember' ? 'saved' : 'forgotten';
                    return;
                }
                check(card.nickname === nickname);
                const { match, revision } = card;
                if (expected && expected.revision !== revision) {
                    this.aliasStatus = 'changed';
                } else if (privacy) {
                    // Recovery never retains customer details, even if eligibility changed mid-request.
                    if (revision) {
                        this.aliasResult = { nickname, revision };
                        if (!match) this.aliasStatus = 'inactive';
                    } else this.aliasStatus = 'missing';
                } else if (!selecting && revision && !match) {
                    this.aliasResult = { nickname, revision };
                    this.aliasStatus = 'inactive';
                } else if (!revision || !match || match.expires_at <= time || match.confirmed_at > time) {
                    this.aliasStatus = 'missing';
                } else if (!selecting) {
                    this.aliasResult = { nickname, revision, match };
                } else if (revision !== result.revision || match.party_code !== result.match.party_code
                    || match.party.id !== result.match.party.id || match.party.label !== result.match.party.label) {
                    this.aliasStatus = 'changed';
                } else {
                    this.clearStatementPage(true);
                    this.aliasChoice = { ...match.party, code: match.party_code };
                    this.statementForm.party_code = match.party_code;
                    this.$nextTick?.(() => {
                        if (active(token) && this.aliasChoice?.id === match.party.id && codeField?.isConnected) codeField.focus();
                    });
                }
            });
        },
    };
}
