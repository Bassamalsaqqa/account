# Android review method and limits

[Source identities, review scope and exact keyboard-inset timing](pinned-sources.md)

The candidate is [df5212895cbcd8fd281a008f7858b6ea97dafcc4](https://github.com/Bassamalsaqqa/small-trader-android/commit/df5212895cbcd8fd281a008f7858b6ea97dafcc4). Its application tree is `75a4c576769547435146234c30a53fd4036a508c`. The original [Account packet](https://github.com/Bassamalsaqqa/account/tree/4b77dea5f177668e81e878221d30bd3a6a52c469) is retained byte for byte under main and supplement. This index adds classification, links and review findings. It does not include Assistant #44.

## Rendered and functional checks

| Evidence | Scope | Remaining limit |
|---|---|---|
| [331 focused methods](../../main/focused.csv) and [67 visual methods](../../main/methods.csv) | All passed without skips in their original runs. Includes the prior six failures and launch resolver tests. | Test sets overlap. Never add them to claim a distinct test count. |
| [551 main renders](../../main/frames.json) | Synthetic SDK 35 Robolectric native Canvas, including phone, landscape, tablet, light and dark variants. | A render is a state. It cannot certify full workflow or pixel fidelity. |
| [20 additional filter renders](../../main/filters.json) | Five choices per language and theme, 320 × 720 dp mdpi, 200% text. Selected underline samples, full targets and selection behavior. | Contrast samples apply only to the specified mark and fill. |
| [179 workflow renders](../../main/journeys.json) | Test method, actual host, font scale, window, dimensions and digest per frame. | [173 distinct image digests](../../main/workflow-groups.json). Shared invoice detail and unchanged scrolled viewports are retained. |
| [Supplement](../../supplement/README.md) | [84 passing tests](../../supplement/RESULTS.xml), 107 bilingual pairs, 214 distinct images. [Test-only patch](../../supplement/test-only.patch) and [scenario descriptions](../../supplement/SCENES.csv) supplied. | Window-only states do not establish authorized caller entry or persistence. |
| [Original comparison](../../main/comparison/index.html) and [earlier design comparison](../../main/vs-2309c567/index.html) | 276 baseline frames at 3b961573 and 316 at 2309c567. See [change and size counts](../../main/checks.json). | Changed pixels and changed sizes are not automatic passes. |
| [Lookup measurement](../../main/performance/summary.json) | 20 fresh JDK processes per revision using matched compiled lookup and harness classes. | Shared-worker JVM results only. No device speed, frame time or save latency claim. |
| [Hosted Verify](https://github.com/Bassamalsaqqa/small-trader-android/actions/runs/52930970290/job/163883525086) | The pinned run passed fallback, both contract modes, debug units, lint variants and unsigned R8. | This is not authorization to release. |

At 320 × 720 dp, Home differentiates missing, empty and populated recent history. At 320 × 648 dp, the account picker test reserves 24 dp for status and 48 dp for navigation and uses Compose scroll-to-key plus a tap at 200% text. The supplemental 390 × 844 dp xhdpi test starts at the initial picker position, swipes through the actual list and checks identity, balance and the selected ID in both languages for customer collection and supplier payment. A separate supplemental check reaches Home history at 320 × 648 dp without a new image. These are simulated hosts. See the [Home and account method](../../main/README.md#home-and-account-selection) and [test description](../../supplement/README.md).

Keyboard evidence includes exact code submission with Enter and IME actions, retained search focus under simulated resize, cursor width, text glyph/layout assertions, first-layout actions, and selected/denied semantics. The customer-history regression checks that loading and failure never announce a false zero, then verifies empty, populated and successful retry states. See [spacing](../../main/spacing.json) and [selection samples](../../main/selection.json). No observed announcement or physical keyboard is inferred from semantics.

## Device boundary

| Environment | Observation on 31 December 2026 | Result |
|---|---|---|
| Synthetic JVM | Existing native Android Canvas and Compose tests at the pinned revision, plus the separate test-only supplement. | Rendered evidence only |
| T3 local Android emulator | SmallTrader_API35 booted. The bound app inventory returned the standard app ID and three historical QA variants. Their revision and isolated demo configuration could not be authenticated as this build. No target was opened, signed, installed, reconfigured or sent to a service. | Runtime, software keyboard and screen-reader behavior unverified |
| Physical Android | The T3 list contained zero physical devices. | Blocked |
| TalkBack | No TalkBack app appeared in the emulator inventory and no verified build was available. | Blocked |
| Merchant, signed upgrade, real network, printing and device sharing | No approved real-world execution in this packet. | Incomplete or held |

The initial T3 shutdown request reported a hub error. A subsequent T3 listing confirmed the emulator powered off, the panel closed, and the host process exited. No other session was used.

## How to interpret coverage

- [Original coverage](../../main/ANDROID.csv) and [journeys](../../main/JOURNEYS.csv) are unchanged. The [updated copies](../coverage/README.md) retain every source identifier and criterion. Evidence paths in the copies are relative to the **root** of this archive.
- 225 Android entries include component declarations, windows, launch branches and observers. Main and supplement overlap. Their union has 214 entries with English and Arabic image references. Four offline pilot entries remain behind the original gate. Seven other application, routing, theme and connectivity entries lack a dedicated pair.
- 43 Android or shared journey rows have related proof. The 12 Web-only rows remain delegated to the Web register. A related image can demonstrate only one step of a journey. Test-class links indicate where to inspect the related assertions.
- The independent Home and picker review inspected ten primary images. Its supplemental scope included eight bilingual scene pairs covering balances, collect, pay, expense, reports, cash count, receipt actions and receipt controls. A label of “Reviewed scene only” records an association with that limited inspection. It grants no automatic approval of a particular component or workflow. Earlier content is partly above the viewport in the scrolled English collection and expense examples.
- FAIL indicates a confirmed short-height constraint at this pin. BLOCKED records a missing device/build prerequisite or a held action. OPEN records incomplete qualification. PASS and EXCLUDED require independent evidence and a reviewer. The [original checker](../coverage/coverage.log) still reports incomplete Android rows. Review the [finding decisions](findings.md) before using the images.

No economic, permission, offline activation, merge, production, distribution or signing change is authorized by this evidence.
