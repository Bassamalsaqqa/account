# Sales follow-up on web and Android

This optional extension to profiles v1 leaves the JSON bodies unchanged. To request support, send `X-Assistant-Follow-Up: 1` on `profiles/capabilities`. Require the same response header, the `ask` action and the `sales.summary` metric. A missing or unrecognized response header disables local resolution. The shop must enable follow-ups and questions, allow this report, and grant the user access to the assistant and sales report.

Send the first question as an ordinary typed ask. After a successful sales summary, the client can resolve one follow-up while that result remains the last visible exchange. Show the complete question in the conversation. Send it to `profiles/ask` with a new request key and the opt-in header. The response is an ordinary sales insight without a header requirement. The server computes the previous calendar month in the shop timezone and rechecks policy, report grants and session or device on every request, including retries. No operation or context reference is accepted. The service stores a request fingerprint for replay isolation and no conversation or saved report.

| First question | Next question | Complete ask |
|---|---|---|
| Sales this month in USD | Same as last month but after returns | Sales last month in USD after returns |
| كم بعنا هالشهر USD؟ | نفس الشي الشهر الماضي بعد المرتجعات؟ | كم بعنا الشهر الماضي USD بعد المرتجعات؟ |
| Sales this month | Same as last month but after returns | Sales last month after returns |
| كم بعنا هالشهر؟ | نفس الشي الشهر الماضي بعد المرتجعات؟ | كم بعنا الشهر الماضي بعد المرتجعات؟ |

Accept optional final question marks and normalize supported currency codes to uppercase (ILS, USD, JOD, EUR). Preserve an omitted filter. Never combine currencies on the client. Discard context on any intervening attempt, loss of visibility, workspace or identity change, or at 1,200 seconds by either wall or monotonic time. Reject negative elapsed times. If the follow-up cannot be resolved, retain the input and ask for a complete question locally. Independent questions remain available.
