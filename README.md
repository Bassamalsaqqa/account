# Small Trader Accounting

<!-- proprietary-license-notice: Bassamalsaqqa -->
> **License:** Proprietary. Copyright (c) 2026 Bassamalsaqqa. Original application code reserves all rights; third-party dependencies retain their own licenses. See [LICENSE](LICENSE) and [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).

Arabic-first, bilingual invoicing, inventory and double-entry accounting for shops. The tenant workspace and platform console share Laravel, Livewire and MariaDB. Production runs on shared hosting.

## Current status

**b1.8 is the disabled Assistant review candidate** on top of the standalone b1.7 Ink & Jade redesign. It requires twelve additional migrations even with every rollout switch off. Read the [capability and evidence index](docs/integration/assistant-v2.md), [controlled release checklist](docs/CONTROLLED_RELEASE_CHECKLIST.md) and [human confirmation proposal](docs/adr/0014-assistant-human-confirmation.md). Production access, activation, provider use and delivery are separate decisions.

Android 1.4.15 (21) requires b1.6 or a verified compatible successor. In a disposable company, retry product creation after a lost reply with the original request and key. Expect one product with the selected unit and no stock change.

Identify the source with `VERSION` and `git rev-parse HEAD`. Match the deployed commit, release metadata and both asset manifests to the private receipt. Unstamped builds show “Build unverified”.

The previous verified pair, [b1.5](https://github.com/Bassamalsaqqa/account/commit/9fcea74361470aeabd02a8ff7429ac1bd6ccabcb) and [Android 1.4.14 (20)](https://github.com/Bassamalsaqqa/small-trader-android/commit/14f5e2ffe12d73b40fe2b525ff2a71f95542a27f), supported authorized online sales and recovery. Offline capture and subscription enforcement were off.

Mobile document discounts, exclusive shift close, voice and WhatsApp remain on hold. Cash counts record observations and leave shifts open. [Acceptance](https://github.com/Bassamalsaqqa/account/issues/112) still requires merchants and approved devices.

## Documentation index

| Task | Authoritative references |
|---|---|
| Start a local workspace, run tests or qualify a release | [Setup and operations](docs/SETUP_AND_OPERATIONS_GUIDE.md), [performance tools](tools/performance/README.md) |
| Check a business rule | [Product](PRODUCT.md), [master specification](docs/SMALL_TRADER_ACCOUNTING_MASTER_SPEC_v1.0.md), [engineering blueprint](docs/ENGINEERING_BLUEPRINT_v1.0.md), [decisions](docs/adr/) |
| Change a screen | [Design](DESIGN.md), [workflow rules](docs/UI_WORKFLOW_RULES.md), [roles and routes](docs/UX_ROUTE_WORKFLOW_MATRIX.md) |
| Review authority or sensitive operations | [Engineering safeguards](AGENTS.md), [support sessions](docs/PLATFORM_SUPPORT_VIEW.md), [opening inventory](docs/CONTROLLED_OPENING_INVENTORY_IMPORT.md), [company export](docs/COMPANY_DATA_EXPORT_V1_CONTRACT.md) |
| Check mobile compatibility | [V1 contract](docs/integration/mobile-v1/ADR-0001-mobile-v1-contract.md), [settlements](docs/integration/MOBILE_V1_SETTLEMENT_TARGETS_CONTRACT.md), [V2 pilot](docs/integration/mobile-v2-offline-sale-pilot.md), [discount proposal](docs/integration/PROPOSED_DOCUMENT_DISCOUNT_MOBILE_CONTRACT_EXTENSION.md) |
| Deploy or restore | [Recovery](docs/PHASE_10_BACKUP_RESTORE_RUNBOOK.md), [Hostinger](docs/HOSTINGER_DEPLOYMENT_GUIDE.md), [release and reopening](docs/CONTROLLED_RELEASE_CHECKLIST.md), [reconciliation](docs/RECONCILIATION_OPERATIONAL_GUIDE.md) |
| Retrieve prior checks | [Historical evidence](docs/evidence/README.md) |
