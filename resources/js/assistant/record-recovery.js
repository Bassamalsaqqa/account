import { check } from './protocol.js';
import { recoveryStore } from './recovery.js';
import { catalogVersion, directoryVersion, draftVersion, profile, purchaseVersion, quoteVersion, updateVersion, version } from './record-terms.js';

// Keep existing records and updates in their original namespace. Only open
// the selected encrypted entry, even when stepping between profiles.
export function recordRecovery(config, services) {
    const groups = [
        ['records', services.recordStore, [version, updateVersion]],
        ['drafts', services.draftStore, [draftVersion]],
        ['catalog', services.catalogStore, [catalogVersion]],
        ['directories', services.directoryStore, [directoryVersion]],
        // A rollout pause must preserve lookup of an uncertain outcome.
        ['purchases', services.purchaseStore, [purchaseVersion]],
        ['quotes', services.quoteStore, [quoteVersion]],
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
    function verify(group, data) {
        const versions = ['record_version', 'update_version', 'draft_version', 'catalog_version', 'directory_version', 'quote_version', 'purchase_version'];
        check(group.profiles.includes(profile(data)) && data.company_id === config.company
            && versions.filter(key => Object.hasOwn(data, key)).length === 1
            && versions.some(key => data[key] === 1)
            && (data.purchase_version === 1 ? !Object.hasOwn(data, 'target_digest')
                : data.record_version === 1 || /^sha256:[0-9a-f]{64}$/.test(data.target_digest)), 'DENIED_WITHOUT_DATA');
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
                if (page.saved) verify(group, page.saved);
                current = group;
                position = page.position;
                return counts(group, page);
            }
            return {};
        },
    };
}
