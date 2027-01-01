package com.example

import android.graphics.Bitmap
import android.graphics.Canvas
import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.size
import androidx.compose.ui.unit.dp
import androidx.compose.material3.Surface
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.ViewRootForTest
import androidx.compose.ui.test.*
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import com.example.data.OfflineDemoTraderRepository
import com.example.data.mobile.contract.*
import com.example.data.mobile.outbox.*
import com.example.data.mobile.readclient.*
import com.example.model.*
import com.example.ui.*
import com.example.ui.components.*
import com.example.ui.navigation.MerchantAction
import com.example.ui.screens.*
import com.example.ui.shell.*
import com.example.ui.staff.*
import com.example.ui.theme.SmallTraderTheme
import com.example.viewmodel.*
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import org.robolectric.shadows.ShadowDialog
import java.io.File
import java.math.BigDecimal

@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [35], qualifiers = "w390dp-h844dp-xhdpi")
class ExpandedNativeTest {
    @get:Rule val rule = createAndroidComposeRule<ComponentActivity>()
    private val model by lazy { TraderViewModel(OfflineDemoTraderRepository()) }
    private val data get() = model.uiState.value
    private var lang by mutableStateOf(AppLanguage.EN)
    private val id = ServerUlid("01JCV8X9M2NQW3TYZ4R5S67891")
    private val health = OutboxHealthResult(OutboxHealthStatus.AUTH_BLOCKED, 2, 0, false,
        "Sign in again to check saved sales.", "سجّل الدخول من جديد للتحقق من المبيعات المحفوظة.", isScopeLocked = true)
    private val staff get() = StaffWorkspaceUiState(language = lang,
        availableCompanies = listOf(SafeCompanyViewData("1", "Test A"), SafeCompanyViewData("2", "Test B")))
    @org.junit.Before fun verifyFlags() {
        check(!BuildConfig.OFFLINE_OWNER_PILOT)
        check(!BuildConfig.STAFF_READ_WORKSPACE)
        check(!BuildConfig.STAFF_ALLOW_HTTP_LOOPBACK)
    }
    private fun capture(name: String, dialog: Boolean = false, popup: Boolean = false) {
        rule.mainClock.advanceTimeBy(480)
        rule.waitForIdle()
        // Robolectric cannot PixelCopy the popup. Draw its own Android Compose root.
        val menu = if (popup) rule.onNode(isPopup()).assertIsDisplayed().fetchSemanticsNode().root as ViewRootForTest else null
        val bitmap = rule.runOnIdle {
            val view = when {
                menu != null -> menu.view.also { check(it.rootView !== rule.activity.window.decorView) }
                dialog -> requireNotNull(requireNotNull(ShadowDialog.getLatestDialog()).also {
                    check(it.isShowing)
                }.window).decorView
                else -> rule.activity.window.decorView
            }
            Bitmap.createBitmap(view.width, view.height, Bitmap.Config.ARGB_8888).also { view.draw(Canvas(it)) }
        }
        val dir = File(requireNotNull(System.getenv("TRADER_VISUAL_OUTPUT_DIR")))
        dir.mkdirs()
        val file = File(dir, "$name-${lang.code}.png")
        file.outputStream().use { check(bitmap.compress(Bitmap.CompressFormat.PNG, 100, it)) }
        bitmap.recycle()
        check(file.length() > 1000)
    }
    private fun pair(content: @Composable (TraderUiState) -> Unit, steps: () -> Unit) {
        val base = data
        rule.setContent {
            key(lang) {
                SmallTraderTheme(darkTheme = false, isRtl = lang == AppLanguage.AR) {
                    Surface(Modifier.fillMaxSize()) { content(base.copy(language = lang)) }
                }
            }
        }
        for (language in listOf(AppLanguage.EN, AppLanguage.AR)) {
            rule.runOnIdle { lang = language }
            rule.waitForIdle()
            steps()
        }
    }
    private fun screen(name: String, content: @Composable (TraderUiState) -> Unit) =
        pair(content) { capture(name) }
    private fun modal(name: String, content: @Composable (TraderUiState) -> Unit) =
        pair(content) { capture(name, true) }

    @Test fun account() = modal("account") { AccountBottomSheet(it, {}, {}) }
    @Test fun scanner() = modal("scanner") { SimulatedBarcodeScannerSheet(it, {}, {}, {}, {}, {}, {}) }
    @Test fun printer() = modal("printer") { BluetoothPrinterModalSheet(it, {}, {}, {}, {}, {}, {}) }
    @Test fun quickItem() = modal("quick-item") { CustomQuickItemDialog(lang, {}, { _, _ -> }) }
    @Test fun expense() = pair({ AddExpenseDialog(it, {}, {}, { _, _, _, _ -> error("No expense") }) }) {
        val label = rule.onNodeWithText(lang.tr("الرصيد الدفتري الحالي بالصندوق", "Current drawer book cash"))
        val cash = rule.onNodeWithText(StitchBidiUtils.formatIls(data.expectedBookCashIls), useUnmergedTree = true)
        label.performScrollTo()
        cash.performScrollTo().readable()
        label.readable()
        field("confirm_add_expense_button").assertIsDisplayed()
        capture("expense", true)
    }
    @Test fun shift() = modal("shift") { ShiftCloseDialog(it, {}, { _, _ -> }) }
    @Test fun customer() = modal("customer") { AddCustomerDialog(lang, {}, { _, _, _ -> }) }
    @Test fun denied() = modal("customer-denied") {
        AddCustomerDialog(lang, {}, { _, _, _ -> }, permissionDenied = true, isRecovering = true)
    }
    @Test fun picker() = modal("picker") {
        CustomerPickerModalSheet(it.customers, null, 0.0, lang, {}, {}, state = it)
    }
    @Test fun quick() = modal("quick") { QuickActionSheet(it, {}, {}) }
    // Use Robolectric's frame clock for lazy prefetch during touch swipes.
    @Config(instrumentedPackages = ["androidx.compose.foundation.lazy.layout"])
    @Test fun collect() = pickAccount(true)
    @Config(instrumentedPackages = ["androidx.compose.foundation.lazy.layout"])
    @Test fun pay() = pickAccount(false)

    private fun pickAccount(collect: Boolean) {
        val picked = mutableListOf<String>()
        val action = if (collect) MerchantAction.COLLECT else MerchantAction.PAY
        val customer = data.customers.last()
        val supplier = data.suppliers.last()
        check(customer.id == "cust_05" && customer.balanceExact == BigDecimal("-50.00"))
        check(supplier.id == "sup_03" && supplier.netBalanceExact == BigDecimal("318.00"))
        val last = if (collect) customer.id else supplier.id
        val extra = (1..8).map { "extra_0$it" }
        var longList by mutableStateOf(false)
        pair({ base ->
            key(longList) {
                val state = if (!longList) base else base.copy(
                    customers = extra.map { customer.copy(id = it, phone = "0595-2109${it.takeLast(2)}") } + base.customers,
                    suppliers = extra.map { supplier.copy(id = it, phone = "09-23456${it.takeLast(2)}") } + base.suppliers)
                QuickPartyPickerDialog(state, action, {}, {}, {},
                    { p -> picked += "collect-${p.id}" }, { p -> picked += "pay-${p.id}" })
            }
        }) {
            val tag = "quick_party_option_$last"
            val row = field(tag)
            val scene = if (collect) "collect" else "pay"
            fun line(value: String) {
                rule.onNode(hasAnyAncestor(hasTestTag(tag)) and hasText(value, substring = true),
                    useUnmergedTree = true).readable()
            }
            fun visible() = rule.onAllNodesWithTag(tag).fetchSemanticsNodes().singleOrNull()?.let {
                it.boundsInRoot.height > 0 && row.getBoundsInRoot() == row.getUnclippedBoundsInRoot()
            } == true
            for (extend in listOf(false, true)) {
                rule.runOnIdle { longList = extend }
                val first = if (extend) extra.first() else if (collect) data.customers.first().id else data.suppliers.first().id
                field("quick_party_option_$first").assertIsDisplayed()
                if (extend) check(!visible())
                val list = field("quick_party_options")
                for (step in 1..6) {
                    list.performTouchInput { swipeUp() }
                    rule.waitForIdle()
                    if (visible()) break
                }
                row.assertIsDisplayed()
                check(visible())
                line(if (collect) customer.name(lang) else supplier.name(lang))
                line("#$last")
                line(requireNotNull(if (collect) customer.phone else supplier.phone))
                line(if (collect) customer.address(lang) else supplier.company(lang))
                line(if (collect) "-50.00" else "318.00")
                if (!extend) capture(scene, true)
                val before = picked.size
                row.performTouchInput { click() }
                rule.runOnIdle { check(picked.size == before + 1 && picked.last() == "$scene-$last") }
            }
            rule.runOnIdle { longList = false }
        }
    }
    @Test fun supplier() = modal("supplier") { SupplierEditorDialog(null, true, lang, {}, { _, _, _ -> }) }
    @Test fun purchase() = modal("purchase") { ReceivePurchaseBillDialog(it, {}) }
    @Test fun goods() = modal("goods") {
        val bill = PurchaseBill("b1", "TEST-01", it.suppliers.first().id, totalExact = BigDecimal("30.00"),
            expectedProductId = it.products.first().id, expectedQuantity = 3)
        PhysicalGoodsReceiptDialog(bill, it.products, lang, {})
    }
    @Test fun purchaseReturn() = modal("purchase-return") { PurchaseReturnPreviewDialog(it.suppliers.first(), lang, {}) }
    @Test fun purchaseDenied() = modal("purchase-denied") {
        PurchaseRecoveryDialog(it.copy(currentSession = it.currentSession.copy(permissions = emptySet(), isDemoSession = false)), {}, {}, {})
    }
    @Test fun purchaseRecovered() = modal("purchase-recovered") {
        PurchaseRecoveryDialog(it.copy(recoveredPurchase = it.purchaseBills.first()), {}, {}, {})
    }
    @Test fun bill() = modal("bill") { state ->
        BillDialog(state.purchaseBills.first(), state, {}) { bill ->
            PurchaseBillDetailView(bill, state.suppliers.find { it.id == bill.supplierId }, state, lang, {}, {}, null)
        }
    }
    @Test fun billVoid() = modal("bill-void") {
        BillDialog(it.purchaseBills.first().copy(status = "void"), it, {}) { error("Void bill details") }
    }
    @Test fun product() = modal("product") {
        ProductEditorDialog(it.products.first(), lang, true, {}, { _, _, _, _, _, _, _, _, _, _, _, _, _ -> })
    }
    @Test fun customerPayment() = modal("customer-payment") {
        CustomerPaymentCollectionDialog(it.customers.first { !it.isWalkIn }, lang, {},
            onConfirmPaymentExact = { _, _, _, _, _ -> }, settlementTargets = listOf(
                SettlementTarget("invoice", "1", "INV-01", "2026-01-02", originalAmountExact = BigDecimal.TEN,
                    allocatedAmountExact = BigDecimal.ZERO, remainingAmountExact = BigDecimal.TEN)))
    }
    @Test fun supplierPayment() = modal("supplier-payment") {
        PaySupplierDialog(it.suppliers.first(), lang, {}, { _, _, _ -> error("No payment") }, targetsError = "offline")
    }
    @Test fun saleLocked() = screen("sale-locked") {
        SaleRecoveryScreen(it.copy(isSaleQueueLocked = true, activeReceipt = it.invoices.first().copy(outboxStatus = "auth_blocked")), {}, {})
    }
    @Test fun salePending() = screen("sale-pending") {
        SaleRecoveryScreen(it.copy(isNetworkOffline = true, activeReceipt = it.invoices.first().copy(outboxStatus = "pending")), {}, {})
    }
    @Test fun locked() = screen("locked") { StaffLockedScreen(null, lang, {}) }
    @Test fun storage() = screen("storage") { StaffStorageFailedScreen(null, lang, {}, {}) }
    @Test fun offline() = screen("offline") { StaffOfflineScreen(null, lang, {}) }
    @Test fun unconfigured() = screen("unconfigured") { StaffUnconfiguredScreen(lang) }
    @Test fun recovery() = screen("outbox") { StaffOutboxRecoveryScreen(health, lang, {}) }
    @Test fun loadFailed() = screen("load-failed") { TraderRepositoryLoadFailedScreen(null, lang, {}, {}) }
    @Test fun signIn() = screen("sign-in") { StaffSignInScreen(staff, { _, _, _ -> }, {}, {}) }
    @Test fun mfa() = screen("mfa") { StaffMfaScreen(staff, { _, _ -> }, {}, {}) }
    @Test fun recoveryCode() = screen("mfa-recovery") {
        StaffMfaScreen(staff.copy(mfaMode = MfaMode.RECOVERY_CODE), { _, _ -> }, {}, {})
    }
    @Test fun company() = screen("company") { StaffCompanySelectScreen(staff, {}, {}) }
    @Test fun restricted() = pair({
        RestrictedOfflineScreen("https://test.invalid", lang, {}, {})
    }) {
        rule.waitUntil(5_000) { rule.onAllNodesWithTag("offline_hold_notice").fetchSemanticsNodes().isNotEmpty() }
        field("offline_hold_notice").assertIsDisplayed().assertTextContains(
            lang.tr("إذن البيع غير متاح أو انتهت صلاحيته", "Offline access is unavailable or expired"), substring = true)
        field("offline_prepare").assertDoesNotExist()
        rule.onNodeWithText(lang.tr("بيع نقدي دون اتصال", "Offline cash sale")).assertDoesNotExist()
        capture("restricted")
    }
    @Test fun expenseRecovery() = modal("expense-recovery") {
        AddExpenseDialog(it.copy(expenseRecovery = ExpenseRecovery.Check), {}, {}, { _, _, _, _ -> })
    }
    @Test fun pendingRows() = screen("queue-rows") {
        androidx.compose.foundation.layout.Column {
            LeaseExpiry(com.example.data.mobile.contract.v2.OfflineSaleLease(
                ClientUuid("3fa85f64-5717-4562-b3fc-2c963f66afa6"), id, id,
                ClientUuid("3fa85f64-5717-4562-b3fc-2c963f66afa7"), "test-v1",
                "2026-01-01T00:00:00Z", "2026-01-01T08:00:00Z", 0, BigDecimal.ZERO, "ILS", 2,
                id, id, id, null, null, null, 8, 10, BigDecimal("500.00")), lang)
            listOf(OutboxStatus.PENDING, OutboxStatus.AUTH_BLOCKED, OutboxStatus.CONFLICT).forEachIndexed { i, status ->
                PendingSaleRow(com.example.data.mobile.offline.PendingCashSale("TEST-00$i", BigDecimal("42.00"), "ILS", status), lang)
            }
        }
    }
    @Test fun purchaseHistory() = screen("purchase-history") {
        androidx.compose.foundation.layout.Column {
            PurchaseHistoryNotice(it.copy(purchaseHistoryStatus = com.example.data.PurchaseHistoryStatus.FAILED), {})
            PurchaseBillRow(it.purchaseBills.first(), lang, {})
            SupplierPaymentRow(SupplierPayment("1", it.suppliers.first().id, "2026-01-01",
                BigDecimal("15.00"), lang.tr("نقداً", "Cash"), allocatedAmountExact = BigDecimal("15.00")), lang)
        }
    }
    @Test fun catalogError() = screen("catalog-error") { CatalogLoadStatus(ReadStatus.FAILED, lang, {}) }
    @Test fun catalogInvalid() = screen("catalog-invalid") { CatalogGuardNotice(CatalogGuardState.SCOPE_INVALIDATED, lang, "", {}) }
    @Test fun catalogRetry() = screen("catalog-retry") { CatalogGuardNotice(CatalogGuardState.SEARCH_ERROR, lang, "Test", {}) }
    @Test fun invoiceDenied() = screen("invoice-denied") { InvoicesHistoryScreen(it.copy(invoiceAccessDenied = true), {}, {}) }
    @Test fun continuation() = screen("continuation") {
        PartySearchContinuation(it.copy(customerSearchHasMore = true, customerSearchNextCursor = "next"), true, {})
    }
    private fun field(tag: String) = rule.onNodeWithTag(tag)
    private fun search(tag: String, query: String, row: String? = null) {
        val input = field("${tag}_search_input")
        val label = if (tag == "invoice") lang.tr("رقم الفاتورة أو الزبون", "Invoice or customer")
            else lang.tr("الاسم أو الهاتف", "Name or phone")
        val clear = rule.onNodeWithContentDescription(lang.tr("مسح البحث", "Clear search"))
        input.assertIsDisplayed().assertTextContains("")
        rule.onNodeWithText(label, useUnmergedTree = true).assertIsDisplayed()
        clear.assertDoesNotExist()
        capture("$tag-idle")
        input.performTextInput(query)
        input.assertTextContains(query)
        rule.onNodeWithText(label, useUnmergedTree = true).assertIsDisplayed()
        clear.assertIsDisplayed()
        row?.let { field(it).assertIsDisplayed() }
        capture("$tag-search")
        input.performTextReplacement("ZZ99999")
        row?.let { field(it).assertDoesNotExist() }
        if (tag == "invoice") rule.onNodeWithText(lang.tr("لا تطابق في الفواتير المحمّلة.", "No match in loaded invoices.")).assertIsDisplayed()
        else field("${tag}_zero_results").assertIsDisplayed()
        capture("$tag-empty")
        clear.performClick()
        input.assertTextContains("")
        clear.assertDoesNotExist()
        row?.let { field(it).assertIsDisplayed() }
        capture("$tag-reset")
    }
    @Test fun customers() = pair({ CustomersScreen(it, {}, {}, {}) }) {
        val party = data.customers.first { !it.isWalkIn }
        search("customer", lang.tr(party.nameAr, party.nameEn).take(4), "customer_row_${party.id}")
    }
    @Test fun suppliers() = pair({ SuppliersScreen(it, {}, {}) }) {
        val party = data.suppliers.first()
        search("supplier", lang.tr(party.nameAr, party.nameEn).take(4), "supplier_row_${party.id}")
    }
    @Test fun invoices() = pair({ state ->
        val sale = remember(state.language) { saleState(state.language) }
        val partial = state.invoices.first().copy(id = "test-1048", invoiceNumber = 1048, items = sale.basket,
            subtotalExact = BigDecimal("172.00"), discountExact = BigDecimal.ZERO, netTotalExact = BigDecimal("172.00"),
            cashReceivedExact = BigDecimal("100.00"), changeReturnedExact = BigDecimal.ZERO,
            isPaidInFull = false, remainingDebitExact = BigDecimal("72.00"), currency = "ILS", currencyMinorUnits = 2,
            customerId = sale.selectedCustomerId, customerNote = lang.tr("زبون تجريبي", "Test customer"))
        InvoicesHistoryScreen(state.copy(invoices = listOf(partial) + state.invoices), {}, {})
    }) {
        search("invoice", "INV-1048", "recent_invoice_1048")
        field("invoice_filter_PARTIAL").performScrollTo().performClick()
        field("invoice_filter_PARTIAL").assertIsSelected()
        field("invoice_search_input").performTextInput("INV")
        field("recent_invoice_1048").assertIsDisplayed()
        capture("invoice-partial")
    }
    @Test fun signOut() = pair({
        UserProfileScreen(it.copy(currentSession = it.currentSession.copy(isDemoSession = false)), {}, {})
    }) {
        field("profile_sign_out").performScrollTo().performClick()
        field("profile_sign_out_cancel").assertIsDisplayed()
        capture("sign-out", true)
        field("profile_sign_out_cancel").performClick()
        field("profile_sign_out_confirm").assertDoesNotExist()
    }
    @Test fun reset() = pair({ BusinessSettingsScreen(it, {}, {}, {}, {}) }) {
        rule.onNodeWithText(lang.tr("إعادة ضبط البيانات المحلية", "Reset Local Session Data")).performScrollTo().performClick()
        capture("reset-confirm", true)
        rule.onNodeWithText(lang.tr("إلغاء", "Cancel")).performClick()
        rule.onNodeWithText(lang.tr("تأكيد التصفير", "Confirm Reset")).assertDoesNotExist()
    }
    private fun workspace(tab: StaffWorkspaceTab, tag: String) = pair({
        val product = ProductCatalogItem(id, "TEST-01", null, lang.tr("زيت", "Oil"), MoneyAmount("35.00"),
            TaxPercentage("16.00"), id, true, NonnegativeDecimalQuantity("10.000000"),
            ProductBaseUnit(id, "KG", lang.tr("كيلوغرام", "Kilogram")),
            ProductDefaultUnit(id, id, PositiveDecimalQuantity("1.0"), MoneyAmount("35.00")), emptyList())
        val customer = CustomerDirectoryItem(id, "TEST-02", lang.tr("زبون تجريبي", "Test customer"), null, false)
        StaffWorkspaceScreen(staff.copy(phase = StaffWorkspacePhase.READ_READY, activeCompany = staff.availableCompanies.first(),
            selectedTab = tab, products = listOf(product), customers = listOf(customer), outboxHealthResult = health),
            {}, {}, {}, {}, {}, {}, {}, {}, {}, {}, {})
    }) {
        capture("staff-$tag")
        val prefix = "staff_${tag}_selector"
        val input = field("${prefix}_input")
        input.performClick().performTextInput("TEST")
        rule.mainClock.advanceTimeBy(500)
        field("${prefix}_dropdown").assertIsDisplayed()
        capture("staff-$tag-matches")
        field("${prefix}_clear_button").performClick()
        input.assertTextContains("")
        field("${prefix}_dropdown").assertDoesNotExist()
        capture("staff-$tag-cleared")
    }
    @Test fun staffProducts() = workspace(StaffWorkspaceTab.PRODUCTS, "product")
    @Test fun staffCustomers() = workspace(StaffWorkspaceTab.CUSTOMERS, "customer")
    @Test fun demoSelector() = pair({ state ->
        val selector = rememberSearchableSelectorState<Product>(idSelector = { it.id }) { query, _, _ ->
            SelectorFetchResult(items = state.products.filter { it.id.contains(query) })
        }
        SearchableDemoProductSelector(selector, lang = lang)
    }) {
        field("demo_product_selector_input").performClick().performTextInput("olive")
        rule.mainClock.advanceTimeBy(500)
        field("demo_product_selector_item_p_olive_oil").assertIsDisplayed()
        capture("demo-matches")
        field("demo_product_selector_item_p_olive_oil").performClick()
        field("demo_product_selector_dropdown").assertDoesNotExist()
        capture("demo-chosen")
    }
    @Test fun createCatalog() = pair({ state ->
        CreateCatalogProductDialog(lang, state.currentSession.copy(isDemoSession = false,
            permissions = setOf("inventory.product.manage")), "ILS", listOf(
            BootstrapUnit(id, "KG", lang.tr("كيلوغرام", "Kilogram"), null, true, 3),
            BootstrapUnit(ServerUlid("01JCV8X9M2NQW3TYZ4R5S67892"), "PC", lang.tr("قطعة", "Piece"), null, false, 0)),
            false, { null }, {}, remember { CatalogForm() }, {}, {})
    }) {
        field("catalog_create_cost").assertDoesNotExist()
        field("catalog_create_name").performTextInput(lang.tr("زيت", "Oil"))
        field("catalog_create_unit").performClick()
        val item = rule.onNodeWithText(lang.tr("قطعة", "Piece"), substring = true).assertIsDisplayed()
        capture("unit-popup", popup = true)
        item.performClick()
        field("catalog_create_unit").assertTextContains(lang.tr("قطعة", "Piece"), substring = true)
        capture("create-product", true)
    }
    private fun reveal(tag: String): SemanticsNodeInteraction {
        if (rule.onAllNodesWithTag(tag).fetchSemanticsNodes().isEmpty())
            rule.onNode(hasScrollToNodeAction()).performScrollToNode(hasTestTag(tag))
        return field(tag).performScrollTo().assertIsDisplayed()
    }
    private fun shell(screen: TraderScreen, steps: () -> Unit) {
        rule.setContent { SmallTraderApp(traderViewModel = model) }
        for (language in listOf(AppLanguage.EN, AppLanguage.AR)) {
            rule.runOnIdle {
                lang = language
                model.navigateTo(TraderScreen.HOME)
                model.clearBasket()
                model.setLanguage(language)
                model.setDarkTheme(false)
                when (screen) {
                    TraderScreen.CUSTOMER_DETAIL -> model.selectCustomerForDetail(data.customers.first { !it.isWalkIn })
                    TraderScreen.RECEIPT -> model.openInvoiceReceipt(data.invoices.first())
                    TraderScreen.PRODUCT_DETAIL -> model.selectProductForDetail(data.products.first { it.id == "p_olive_oil" })
                    TraderScreen.INVOICE_REVIEW -> {
                        model.navigateTo(TraderScreen.NEW_SALE)
                        model.addProductToBasket(data.products.first { it.id == "p_olive_oil" }, 2)
                        model.navigateTo(screen)
                    }
                    else -> model.navigateTo(screen)
                }
                check(data.currentScreen == screen)
            }
            rule.waitForIdle()
            steps()
        }
    }
    @Test fun editCustomer() = shell(TraderScreen.CUSTOMER_DETAIL) {
        reveal("edit_customer_button").performClick()
        field("edit_customer_name_input").assertIsDisplayed()
        capture("edit-customer", true)
    }
    @Test fun statement() = shell(TraderScreen.CUSTOMER_DETAIL) {
        reveal("share_customer_statement_button").performClick()
        field("customer_statement_preview_text").assertIsDisplayed()
        capture("statement", true)
    }
    @Test fun salesReturn() = shell(TraderScreen.RECEIPT) {
        reveal("toggle_invoice_details_button").performClick()
        field("thermal_receipt_paper").assertExists()
        reveal("share_receipt_button").assertIsEnabled()
        field("copy_receipt_text_button").assertIsDisplayed().assertIsEnabled()
        field("thermal_receipt_paper").assertIsDisplayed()
        capture("receipt-actions")
        reveal("toggle_invoice_details_button").performClick()
        field("thermal_receipt_paper").assertDoesNotExist()
        reveal("open_sales_return_preview_button")
        field("receipt_printer_settings_button").assertIsDisplayed()
        capture("receipt-controls")
        field("open_sales_return_preview_button").performClick()
        field("sales_return_impact_summary").assertIsDisplayed()
        capture("sales-return", true)
        field("close_sales_return_preview_button").performClick()
    }
    @Test fun retryReceipt() = pair({
        ReceiptScreen(it.copy(currentSession = it.currentSession.copy(isDemoSession = false,
            permissions = setOf("sales.invoice.view")), activeReceipt = it.invoices.first().copy(
                serverInvoiceUlid = id.value, items = emptyList())), {}, {}, {}, {}, onRetryReceiptDetail = {})
    }) {
        field("receipt_detail_retry").assertIsDisplayed()
        capture("retry-receipt")
    }
    @Test fun stockTransfer() = shell(TraderScreen.PRODUCTS_CATALOG) {
        reveal("open_stock_transfer_preview_button").performClick()
        field("close_stock_transfer_preview_button").assertIsDisplayed()
        capture("transfer", true)
        field("close_stock_transfer_preview_button").performClick()
    }
    @Test fun editPrice() = shell(TraderScreen.PRODUCT_DETAIL) {
        reveal("edit_product_price_button").performClick()
        field("price_input_field").assertIsDisplayed()
        capture("price", true)
    }
    @Test fun adjustStock() = shell(TraderScreen.PRODUCT_DETAIL) {
        reveal("adjust_product_stock_button").performClick()
        field("stock_delta_input").assertIsDisplayed()
        capture("stock", true)
    }
    @Test fun noProducts() = shell(TraderScreen.NEW_SALE) {
        field("product_search_input").performTextInput("ZZ99999")
        field("zero_result_search_state").assertIsDisplayed()
        capture("pos-zero")
        field("clear_search_button").performClick()
    }
    @Test fun quantity() = shell(TraderScreen.INVOICE_REVIEW) {
        reveal("qty_line_${data.basket.first().lineId}").performClick()
        field("edit_line_quantity_input").assertIsDisplayed()
        capture("quantity", true)
        field("edit_line_quantity_input").performTextReplacement("3")
        field("cancel_line_quantity_button").performClick()
        field("edit_line_quantity_input").assertDoesNotExist()
        rule.runOnIdle { check(data.basket.single().quantity.compareTo(BigDecimal("2")) == 0) }
    }
    @Test fun discount() = shell(TraderScreen.INVOICE_REVIEW) {
        reveal("toggle_discount_section_button").performClick()
        reveal("discount_chip_PERCENT_5").performClick()
        rule.runOnIdle { check(data.discountPreset == DiscountPreset.PERCENT_5) }
        capture("discount")
    }
    @Test fun quote() = shell(TraderScreen.INVOICE_REVIEW) {
        reveal("open_quotation_preview_button")
        capture("quotation-actions")
        field("open_quotation_preview_button").performClick()
        field("quotation_preview_text").assertIsDisplayed()
        capture("quotation", true)
    }
    @Test fun drafts() {
        model.addProductToBasket(data.products.first { it.id == "p_olive_oil" }, 1)
        check(model.saveCurrentBasketAsDraft("TEST-01"))
        shell(TraderScreen.INVOICE_REVIEW) {
            reveal("toggle_saved_drafts_button").performClick()
            val tag = "resume_draft_${data.savedDrafts.first().id}"
            reveal(tag)
            capture("drafts")
            field(tag).performClick()
            field("confirm_replace_basket_dialog").assertIsDisplayed()
            capture("replace-draft", true)
            field("cancel_replace_basket_button").performClick()
            rule.runOnIdle { check(data.basket.first().quantity.compareTo(BigDecimal("2")) == 0) }
        }
    }
    @Composable private fun review(state: TraderUiState) {
        InvoiceReviewScreen(state, {}, {}, {}, {}, {}, {}, {}, {}, {}, onSelectLineTax = { _, _ -> })
    }
    @Test fun emptyReview() = screen("empty-review") { review(it.copy(basket = emptyList())) }
    @Test fun unavailableCustomer() = screen("unavailable-customer") {
        review(it.copy(selectedCustomerId = "missing", basket = listOf(BasketItem(it.products.first(), BigDecimal.ONE))))
    }
    @Test fun unsupportedDiscount() = pair({
        review(it.copy(currentSession = it.currentSession.copy(isDemoSession = false),
            discountPreset = DiscountPreset.PERCENT_5, basket = listOf(BasketItem(it.products.first(), BigDecimal.ONE))))
    }) {
        reveal("unsupported_discount_recovery_card")
        capture("unsupported-discount")
    }
    private fun edit(mode: String) = pair({ state ->
        val product = state.products.first { it.id == "p_olive_oil" }
        val live = mode != "movement"
        val history = com.example.data.mobile.merchantread.LiveStockMovementHistory(product.id, listOf(
            com.example.data.mobile.merchantread.StockMovementItem(id, "receipt", BigDecimal.TEN, "2026-01-01",
                lang.tr("استلام", "Receipt"), BigDecimal("12.00"))))
        ProductDetailScreen(state.copy(selectedProductForDetail = product, selectedProductHistory = if (live) history else null,
            stockMovements = listOf(StockMovement("test", product.id, "2026-01-01", BigDecimal.TEN, "استلام", "Receipt", BigDecimal("12.00"))),
            currentSession = state.currentSession.copy(isDemoSession = !live, permissions = setOf("inventory.product.manage", "inventory.stock.view"))),
            {}, { _, _, _ -> }, { _, _, _ -> },
            loadEdit = { ProductEditSnapshot(product.id, "unit", null, false, null, false, "زيت", "Oil", mode == "live-edit", Unit) },
            saveEdit = { _, _ -> error("No save") },
            reviewEdit = { if (mode == "pending-edit") com.example.data.ProductionTraderRepository.EditReview(
                product.id, Unit, "test", "test", mapOf("name_en" to ("Oil" to "Olive Oil"))) else null },
            retryEdit = { error("No retry") })
    }) {
        if (mode.endsWith("movement")) {
            reveal("stock_movement_" + if (mode == "movement") "test" else id.value)
            capture(mode)
        } else {
            reveal("edit_product_button").performClick()
            val label = when (mode) {
                "pending-edit" -> lang.tr("ترك الطلب معلّقًا", "Leave unresolved")
                "web-edit" -> lang.tr("التعديل متاح عبر الويب فقط.", "Edit this product on the web.")
                else -> lang.tr("الاسم بالعربية", "Arabic name")
            }
            rule.onNodeWithText(label, useUnmergedTree = true).assertIsDisplayed()
            capture(mode, true)
        }
    }
    @Test fun pendingEdit() = edit("pending-edit")
    @Test fun webEdit() = edit("web-edit")
    @Test fun liveEdit() = edit("live-edit")
    @Test fun movement() = edit("movement")
    @Test fun liveMovement() = edit("live-movement")
    @Test fun reports() {
        var approved by mutableStateOf(false)
        var open by mutableStateOf(false)
        val shift = com.example.data.mobile.merchantread.LiveShiftSummary(
            shiftDate = "2026-01-02", currency = "USD", currencyMinorUnits = 2, openingFloat = BigDecimal("200.00"),
            cashSales = BigDecimal("1500.00"), cashCollections = BigDecimal("350.00"), cashDisbursements = BigDecimal("100.00"),
            operatingExpenses = BigDecimal("50.00"), expectedCash = BigDecimal("1900.00"), salesCount = 14)
        pair({
            val state = TraderUiState(language = lang, currentSession = it.currentSession.copy(isDemoSession = false,
                permissions = setOf("reports.financial.view", "money.cash.view")),
                liveShiftSummary = if (approved) shift.copy(approvedCashAccountId = id) else shift,
                isShiftCloseDialogOpen = open)
            FinancialReportsScreen(state, onOpenShiftCloseDialog = { show -> open = show })
            if (open) ShiftCloseDialog(state, { open = false }, { _, _ -> error("No count submission") })
        }) {
            field("expected_drawer_cash_value").assertIsDisplayed()
            field("financial_reports_screen").performScrollToKey("observation")
            field("live_shift_close_card").assertIsDisplayed()
            val button = field("open_shift_close_dialog_button")
            button.assertDoesNotExist()
            capture("reports")
            rule.runOnIdle { approved = true }
            button.performScrollTo().assertIsEnabled().performClick()
            field("shift_close_dialog_expected_cash").assertTextEquals(
                WesternFormatters.formatReceiptMoneyBidi(shift.expectedCash, shift.currency, lang)).readable()
            field("shift_close_counted_cash_input").performScrollTo().performTextReplacement("1899.75")
            field("shift_close_counted_cash_input").assertTextContains("1899.75")
            capture("cash-count", true)
            rule.runOnIdle { open = false; approved = false }
        }
    }
    @Test fun taxOptions() = pair({ state ->
        val product = state.products.first().copy(saleCurrencyMinorUnits = 2)
        review(state.copy(basket = listOf(BasketItem(product, BigDecimal.ONE, lineId = "test")),
            saleTaxOptions = listOf(BootstrapTax(id, "TEST", lang.tr("ضريبة تجريبية", "Test tax"),
                TaxPercentage("16.00"), "inclusive", false))))
    }) {
        reveal("sale_tax_test").performClick()
        rule.onNodeWithText(lang.tr("ضريبة تجريبية", "Test tax"), substring = true).assertIsDisplayed()
        capture("tax-popup", popup = true)
    }

    private fun saleState(language: AppLanguage): TraderUiState {
        val party = Customer(id.value, "زبون تجريبي", "Test customer", code = "C-200",
            balanceExact = BigDecimal.ZERO, isDetailLoaded = true)
        val state = TraderUiState(language = language)
        val product = Product(id = "ST-901", sku = "ST-901", nameAr = "صنف تجريبي", nameEn = "Test item",
            category = ProductCategory.ALL, barcode = "", priceExact = BigDecimal("172.00"), unitAr = "قطعة",
            unitEn = "piece", stockCount = 0, accentHex = 0xFF006B57L, isStockTracked = false,
            saleCurrencyMinorUnits = 2, taxRateExact = BigDecimal.ZERO)
        return state.copy(
            businessInfo = state.businessInfo.copy(defaultCurrency = "ILS", defaultCurrencyMinorUnits = 2),
            currentSession = state.currentSession.copy(isDemoSession = false, permissions = setOf(
                "sales.invoice.create", "sales.invoice.post", "money.receipt.create",
                "money.receipt.allocate", "customers.view")),
            customers = listOf(party), selectedCustomerId = party.id, cashInputText = "100.00",
            basket = listOf(BasketItem(product, BigDecimal.ONE, lineId = "test")))
    }

    @Test fun partial() = pair({ state ->
        val sale = remember(state.language) { saleState(state.language) }
        val review = requireNotNull(sale.partialSaleReview())
        check(review.cash.compareTo(BigDecimal("100.00")) == 0 && review.due.compareTo(BigDecimal("72.00")) == 0)
        check(sale.copy(isNetworkOffline = true).partialSaleReview() == null)
        CashPaymentScreen(sale, onSetExactAmount = {}, onUpdateCashText = {}, onAssignCustomer = {},
            onSelectDenomination = {}, onCompleteSale = { error("Unexpected completion") },
            onCompletePartialSale = { error("Unexpected partial sale") })
    }) {
        field("payment_total_due_text").assertIsDisplayed().assertTextContains("172.00", substring = true)
        field("partial_payment_status").assertIsDisplayed().assertTextContains("72.00", substring = true)
        val open = field("review_partial_payment").assertIsDisplayed().assertIsEnabled()
        capture("cash")
        open.performClick()
        field("confirm_partial_payment").assertIsDisplayed().assertIsEnabled()
        for (amount in listOf("172.00", "100.00", "72.00")) {
            rule.onNode(hasAnyAncestor(isDialog()) and hasText("\u2066$amount ₪\u2069"),
                useUnmergedTree = true).assertIsDisplayed()
        }
        capture("partial", true)
        rule.onNodeWithText(lang.tr("إلغاء", "Cancel")).performClick()
        field("confirm_partial_payment").assertDoesNotExist()
        field("cash_tender_input").performScrollTo().assertTextContains("100.00")
    }

    private var compactHome by mutableStateOf(false)
    private fun balances(name: String, grants: Set<String>) = pair({ state ->
        Box(Modifier.fillMaxSize()) {
            val home = postedHomeSample(state.language)
            HomeScreen(TraderUiState(language = state.language, currentSession = state.currentSession.copy(
                isDemoSession = false, permissions = grants), liveHomeMetrics = home),
                {}, {}, {}, {}, {}, {}, {}, {}, {}, {}, {}, {},
                modifier = if (compactHome) Modifier.size(320.dp, 648.dp) else Modifier.fillMaxSize())
        }
    }) {
        val summary = field("home_summary_toggle")
        if ("reports.financial.view" in grants) {
            summary.assertIsDisplayed().performClick()
            rule.onNodeWithText(lang.tr("الأرصدة الحالية", "Current balances")).assertIsDisplayed()
        } else {
            summary.assertDoesNotExist()
            field("home_sales_total").assertDoesNotExist()
        }
        for ((grant, amount) in mapOf("sales.invoice.view" to "172.00", "customers.view" to "72.00",
            "vendors.statement.view" to "43.10", "money.cash.view" to "100.00")) {
            val node = rule.onNodeWithText("\u2066$amount USD\u2069", useUnmergedTree = true)
            if (grant in grants) node.assertIsDisplayed() else node.assertDoesNotExist()
        }
        val recent = field("recent_invoice_1048")
        if ("sales.invoice.view" in grants) {
            recent.assertIsDisplayed()
            rule.onNodeWithText("INV-1048", substring = true, useUnmergedTree = true).readable()
            rule.onNodeWithText(lang.tr("لا توجد فواتير بعد.", "No invoices yet.")).assertDoesNotExist()
        } else {
            recent.assertDoesNotExist()
            rule.onNodeWithText("INV-1048", substring = true, useUnmergedTree = true).assertDoesNotExist()
        }
        capture(name)
        if ("sales.invoice.view" in grants) {
            rule.runOnIdle { compactHome = true }
            val list = field("home_screen_list").assertWidthIsEqualTo(320.dp).assertHeightIsEqualTo(648.dp)
            field("home_sales_total").readable()
            rule.onNodeWithText(lang.tr("الأرصدة الحالية", "Current balances")).readable()
            list.performTouchInput { swipeUp() }
            rule.waitForIdle()
            field("recent_invoice_1047").assertIsDisplayed()
            rule.onNodeWithText("INV-1047", substring = true, useUnmergedTree = true).readable()
            rule.onNodeWithText("45.00", substring = true, useUnmergedTree = true).readable()
            rule.runOnIdle { compactHome = false }
        }
    }
    @Config(instrumentedPackages = ["androidx.compose.foundation.lazy.layout"])
    @Test fun allBalances() = balances("balances", setOf("reports.financial.view", "customers.view",
        "vendors.view", "vendors.statement.view", "purchasing.cost.view", "money.cash.view", "sales.invoice.view"))
    @Test fun limitedBalances() = balances("balances-limited", setOf("reports.financial.view", "customers.view"))
    @Test fun noBalances() = balances("balances-denied", setOf("inventory.stock.view"))

    @Test fun allocate() = pair({ state ->
        val due = BigDecimal("480.00")
        CustomerPaymentCollectionDialog(state.customers.first { !it.isWalkIn }.copy(balanceExact = due), lang, {},
            onConfirmPaymentExact = { _, _, _, _, _ -> error("Unexpected payment") }, settlementTargets = listOf(
                SettlementTarget("invoice", "1048", "INV-1048", "2026-01-02", originalAmountExact = due,
                    allocatedAmountExact = BigDecimal.ZERO, remainingAmountExact = due)))
    }) {
        field("target_checkbox_invoice_1048").performScrollTo().performClick()
        val submit = field("confirm_customer_payment_button")
        val amount = field("target_allocation_input_invoice_1048")
        amount.performScrollTo().assertTextContains(lang.tr("المبلغ المخصّص\u00A0₪", "Amount to apply\u00A0₪"))
        amount.performTextReplacement("500.00")
        rule.onNodeWithTag("target_error_invoice_1048", useUnmergedTree = true).performScrollTo().assertIsDisplayed()
        submit.assertIsNotEnabled()
        capture("allocation-error", true)
        amount.performTextReplacement("١٠٠٫٥٠")
        rule.onNodeWithTag("target_error_invoice_1048", useUnmergedTree = true).assertDoesNotExist()
        field("target_remainder_invoice_1048").performScrollTo().assertIsDisplayed()
            .assertTextContains("379.50", substring = true)
        submit.assertIsEnabled()
        capture("allocation-corrected", true)
    }

    @Test fun invalidAccount() = pair({
        AccountBottomSheet(it.copy(isScopeInvalidated = true), {}, { error("No account navigation") })
    }) {
        rule.onNodeWithText(lang.tr("يرجى تسجيل الدخول مجدداً.", "Please sign in again.")).assertIsDisplayed()
        for (row in listOf("profile", "settings", "reports", "expenses")) {
            field("account_sheet_${row}_row").assertDoesNotExist()
        }
        capture("account-invalid", true)
    }
    @Test fun emptyActions() = pair({
        val session = it.currentSession.copy(isDemoSession = false, permissions = emptySet())
        QuickActionSheet(it.copy(currentSession = session), {}, { error("No merchant action") })
    }) {
        rule.onNodeWithText(lang.tr("لا توجد إجراءات متاحة لحسابك.", "No actions available for this account."))
            .assertIsDisplayed()
        MerchantAction.entries.forEach { field("quick_${it.name.lowercase()}").assertDoesNotExist() }
        capture("quick-denied", true)
    }
    @Test fun supplierReadOnly() = pair({
        val session = it.currentSession.copy(isDemoSession = false, permissions = setOf("vendors.view"))
        val party = it.suppliers.first().copy(balanceOwedExact = BigDecimal("456.78"), advancesExact = BigDecimal.ZERO)
        SuppliersScreen(it.copy(currentSession = session, suppliers = listOf(party),
            readStatus = mapOf(TraderScreen.SUPPLIERS to ReadStatus.READY)), {}, {})
    }) {
        field("supplier_row_${data.suppliers.first().id}").assertIsDisplayed()
        field("total_supplier_payables_value").assertDoesNotExist()
        field("supplier_filter_ALL").assertDoesNotExist()
        field("record_purchase_bill_button").assertDoesNotExist()
        rule.onNodeWithText("456.78", substring = true, useUnmergedTree = true).assertDoesNotExist()
        capture("supplier-read-only")
    }
    @Test fun reportsDenied() = pair({
        FinancialReportsScreen(it.copy(currentSession = it.currentSession.copy(isDemoSession = false,
            permissions = setOf("inventory.stock.view"))))
    }) {
        field("financial_reports_screen").assertIsDisplayed().assertTextContains(
            lang.tr("لا تملك صلاحية عرض تقارير المال.", "You don’t have access to financial reports."))
        field("expected_drawer_cash_value").assertDoesNotExist()
        capture("reports-denied")
    }
}
