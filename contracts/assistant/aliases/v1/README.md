# Customer statement shortcuts v1

Post to `aliases/lookup`, `aliases/remember` and `aliases/forget` under the existing web and mobile Assistant prefixes. Use profiles v1 session, device, no-store, error and timestamp rules. Require the exact company, actor and request key in replies. Retrying the same request uses its original key. Lookup always rechecks current access.

Opt in with `X-Assistant-Aliases: 1` on `profiles/capabilities`. An exact response of `1` permits managing shortcuts with current shared memory consent and customer statement grants. An `erase` response permits removal only. Otherwise hide the controls. Never send a nickname as an ordinary chat question or payment instruction.

Use a trimmed NFC nickname and preserve case in the request. Let the server decide collisions. Save only on explicit confirmation of a customer shown on a statement. Use the current memory consent revision. No overwrite. Display source and age for a match. A non-null match requires a revision. A revision alone permits erasure without identifying a customer. Two nulls mean no available shortcut.

Even a single suggestion requires a deliberate selection. Fetch the nickname again with a fresh key on selection. Reject any changed revision, identity, label, code or expired match. Pin both customer ID and code on the separate statement request. Clear private state on switch, logout, withdrawal or loss of eligibility. Never substitute another record.

Resolve “Forget shortcut Al Nada” and “انسَ اختصار الندى” locally to lookup then confirm deletion of that specific revision. “Forget this shortcut” and “انسَ هالاختصار” require one unambiguous current shortcut. Otherwise ask for the nickname locally. Deletion affects only this user and company. No accounting history changes.

Send party_label exactly as displayed on the selected statement when remembering a customer. A changed label requires a fresh statement. Invisible variation selectors, Hangul fillers and combining grapheme joiners are invalid in nicknames.
