import { payrollProfile, payrollReversalVersion, payrollTarget, payrollVersion } from './record-payroll.js';
import { returnVersion } from './record-returns.js';
import { openingVersion } from './record-openings.js';
import { correctionVersion, stockOpeningVersion } from './record-corrections.js';
import { inventoryVersion } from './record-inventory.js';
import { check, digest, valid } from './protocol.js';
import { recoveryStore } from './recovery.js';
import { amendmentVersion, catalogVersion, directoryVersion, staffVersion, draftVersion, invoicePosting, postingVersion, receivingVersion, profile, purchaseVersion, quoteVersion, updateVersion, version } from './record-terms.js';

// Keep existing records and updates in their original namespace. Only open
// the selected encrypted entry, even when stepping between profiles.
export function recordRecovery(config, services) {
    const groups = [
        ['records', services.recordStore, [version, updateVersion]],
        ['drafts', services.draftStore, [draftVersion]],
        ['catalog', services.catalogStore, [catalogVersion]],
        ['staff', services.staffStore, [staffVersion]],
        ['directories', services.directoryStore, [directoryVersion]],
        // A rollout pause must preserve lookup of an uncertain outcome.
        ['purchases', services.purchaseStore, [purchaseVersion]],
        ['quotes', services.quoteStore, [quoteVersion]],
        ['inventory', services.inventoryStore, [inventoryVersion]],
        ['amendments', services.amendmentStore, [amendmentVersion]],
        ['openings', services.openingStore, [openingVersion]],
        ['corrections', services.correctionStore, [correctionVersion]],
        ['receiving', services.receivingStore, [receivingVersion]],
        ['posting', services.postingStore, [postingVersion]],
        ['stock_openings', services.stockOpeningStore, [stockOpeningVersion]],
        ['payroll', services.payrollStore, [payrollVersion]],
        ['payroll_reversals', services.payrollReversalStore, [payrollReversalVersion]],
        ['returns', services.returnStore, [returnVersion]],
    ].map(([name, supplied, profiles]) => ({
        profiles, store: supplied ?? (config.key && typeof localStorage !== 'undefined'
            ? recoveryStore(config.key, localStorage, 'assistant.web.' + name + '.v1') : null),
    })).filter(group => group.store);
    let current, position;
    const find = data => groups.find(group => group.profiles.includes(profile(data)));
    const count = async group => await group.store.count?.() ?? 0;
    async function counts(selected, page = {}) {
        let total = 0, offset = 0;
        for (const group of groups) {
            if (group === selected) offset = total;
            total += group === selected ? page.count ?? 1 : await count(group);
        }
        return { ...page, count: total, position: offset + (page.position ?? 1) };
    }
    async function verify(group, data) {
        const versions = ['payroll_reversal_version', 'payroll_version', 'record_version', 'update_version', 'draft_version', 'catalog_version', 'directory_version', 'staff_version', 'quote_version', 'purchase_version', 'inventory_version', 'correction_version', 'stock_opening_version', 'amendment_version', 'opening_version', 'posting_version', 'receiving_version', 'return_version'];
        const entityProof = data.return_version === 1 || data.opening_version === 1 || data.inventory_version === 1
            || data.correction_version === 1 || data.stock_opening_version === 1;
        check(group.profiles.includes(profile(data)) && data.company_id === config.company
            && versions.filter(key => Object.hasOwn(data, key)).length === 1
            && versions.some(key => data[key] === 1)
            && (data.purchase_version === 1 || entityProof ? !Object.hasOwn(data, 'target_digest')
                : data.record_version === 1 || /^sha256:[0-9a-f]{64}$/.test(data.target_digest)), 'DENIED_WITHOUT_DATA');
        if (invoicePosting(data) || entityProof || data.amendment_version === 1 || payrollProfile(data)) {
            const ids = [data.request_key, data.client_event_id, data.operation_ref, data.review_ref];
            if (invoicePosting(data)) {
                check(data.revision === 1 && data.scope_digest === await digest({
                    review_digest: data.review_digest, actor: config.actor, company: config.company,
                }), 'DENIED_WITHOUT_DATA');
            }
            if (invoicePosting(data) || data.amendment_version) ids.push(data.source_ref);
            if (payrollProfile(data)) {
                check((data.payroll_reversal_version ? valid(data.target_digest, 'Digest') : data.target_digest === await payrollTarget()) && Array.isArray(data.entity_digests)
                    && data.entity_digests.length === (data.payroll_reversal_version ? 6 : 5) && data.entity_digests.every(hash => valid(hash, 'Digest')),
                'DENIED_WITHOUT_DATA');
            }
            if (entityProof) {
                check(Array.isArray(data.entity_digests) && data.entity_digests.length === (data.opening_version ? 3 : data.inventory_version ? 8 : 7)
                    && data.entity_digests.every(hash => valid(hash, 'Digest')), 'DENIED_WITHOUT_DATA');
            }
            if (payrollProfile(data) || data.return_version || data.opening_version || data.stock_opening_version) {
                const { review_digest, entity_digests } = data;
                check(entity_digests[0] === await digest({ review_digest, id: config.company })
                    && entity_digests[1] === await digest({ review_digest, id: config.actor }), 'DENIED_WITHOUT_DATA');
            }
            // Earlier purchase edits can still be recovered and edited without a saved invoice proof.
            const hasInvoice = data.amendment_version && Object.hasOwn(data, 'invoice_digest');
            if (hasInvoice) check(valid(data.invoice_digest, 'Digest'), 'DENIED_WITHOUT_DATA');
            check(data.protocol_version === 1 && Object.keys(data).length === (invoicePosting(data) || hasInvoice ? 16 : data.amendment_version || payrollProfile(data) ? 15 : 14)
                && ids.every(id => valid(id, 'RequestId')) && new Set(ids).size === ids.length
                && Number.isInteger(data.revision) && data.revision > 0 && data.revision <= 2147483647
                && [data.payload_digest, data.action_digest, data.review_digest].every(hash => valid(hash, 'Digest'))
                && valid(data.dispatched, 'Instant') && valid(data.expires_at, 'Instant') && data.dispatched < data.expires_at,
            'DENIED_WITHOUT_DATA');
        }
    }
    return {
        async count() { return (await counts()).count; },
        async save(data) {
            current = find(data);
            const page = await current.store.save(data);
            position = page?.position;
            return counts(current, page ?? {});
        },
        async forget(data) {
            const group = find(data);
            const remaining = await group.store.forget(data);
            return (await counts(group, { count: remaining ?? 0 })).count;
        },
        async browse(saved, direction) {
            let index = direction && current ? groups.indexOf(current) : 0;
            for (; index >= 0 && index < groups.length; index += direction || 1) {
                const group = groups[index];
                const { store } = group;
                const here = group === current && (saved || direction);
                const page = store.browse
                    ? await store.browse(here ? saved : null, here ? direction : 0, !here && direction < 0)
                    : { saved: here ? saved : await store.read() };
                if (here && direction && page.position === position) continue;
                if (!page.saved && !page.damaged) continue;
                if (page.saved) await verify(group, page.saved);
                current = group;
                position = page.position;
                return counts(group, page);
            }
            return {};
        },
    };
}
