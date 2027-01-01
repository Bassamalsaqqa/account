package com.example

import android.graphics.Bitmap
import android.graphics.Canvas
import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.ui.unit.dp
import androidx.compose.material3.Surface
import androidx.compose.runtime.mutableStateOf
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.*
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.text.TextLayoutResult
import com.example.model.*
import com.example.ui.screens.CashPaymentScreen
import com.example.ui.screens.InvoiceReviewScreen
import com.example.ui.screens.NewSaleScreen
import com.example.ui.theme.SmallTraderTheme
import com.example.viewmodel.PartialSaleReview
import com.example.viewmodel.TraderUiState
import com.example.viewmodel.partialSaleReview
import org.junit.Assert.*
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
@Config(sdk = [35], qualifiers = "w390dp-h844dp-port-mdpi")
class RegisterInvoiceTest {
    @get:Rule val rule = createAndroidComposeRule<ComponentActivity>()

    private fun line(code: String, ar: String, en: String, price: String, qty: Int) = BasketItem(
        Product(
            id = code, sku = code, nameAr = ar, nameEn = en, category = ProductCategory.ALL,
            barcode = "", priceExact = BigDecimal(price), unitAr = "قطعة", unitEn = "piece",
            stockCount = 0, accentHex = 0xFF006B57L, isStockTracked = false,
            saleCurrencyMinorUnits = 2, taxRateExact = BigDecimal.ZERO
        ), qty
    )

    private fun sale(lang: AppLanguage): TraderUiState {
        val party = Customer(
            id = "01JCV8X9M2NQW3TYZ4R5S67892", nameAr = "مكتبة الندى", nameEn = "Al Nada Books",
            code = "C-200", balanceExact = BigDecimal.ZERO, isDetailLoaded = true
        )
        val base = TraderUiState(language = lang)
        return base.copy(
            businessInfo = base.businessInfo.copy(defaultCurrency = "ILS", defaultCurrencyMinorUnits = 2),
            currentSession = base.currentSession.copy(isDemoSession = false, permissions = setOf(
                "sales.invoice.create", "sales.invoice.post", "money.receipt.create",
                "money.receipt.allocate", "customers.view"
            )),
            customers = listOf(party), selectedCustomerId = party.id, cashInputText = "100.00",
            basket = listOf(
                line("ST-301", "ورق تصوير A4", "A4 copy paper", "25.00", 4),
                line("ST-302", "دفتر جامعي", "College notebook", "12.00", 3),
                line("ST-303", "علبة أقلام حبر", "Box of pens", "18.00", 2)
            )
        )
    }

    private fun capture(name: String, dialog: Boolean = false) {
        rule.mainClock.advanceTimeBy(350)
        rule.waitForIdle()
        val bitmap = rule.runOnIdle {
            val window = if (dialog) requireNotNull(requireNotNull(ShadowDialog.getLatestDialog()).window)
                else rule.activity.window
            val view = window.decorView
            Bitmap.createBitmap(view.width, view.height, Bitmap.Config.ARGB_8888).also {
                view.draw(Canvas(it))
            }
        }
        try {
            val dir = File(System.getenv("TRADER_VISUAL_OUTPUT_DIR") ?: "build/native-renders")
            dir.mkdirs()
            val file = File(dir, "jade-$name.png")
            file.outputStream().use { assertTrue(bitmap.compress(Bitmap.CompressFormat.PNG, 100, it)) }
            assertTrue(file.absolutePath, file.length() > 1000)
            println("EVIDENCE_RENDER: $file ${bitmap.width}x${bitmap.height} API35")
        } finally {
            bitmap.recycle()
        }
    }

    private fun inspect(node: SemanticsNodeInteraction, amount: String) {
        val token = "\u2066$amount ₪\u2069"
        node.assertIsDisplayed().assertTextContains(token, substring = true)
        assertEquals(amount, node.getUnclippedBoundsInRoot(), node.getBoundsInRoot())
        val results = mutableListOf<TextLayoutResult>()
        node.performSemanticsAction(SemanticsActions.GetTextLayoutResult) { it(results) }
        val layout = results.single()
        // An intrinsically measured Row can report paragraph overflow for a shorter
        // child. Check the actual laid-out lines and every glyph, including currency.
        assertFalse(amount, layout.didOverflowHeight)
        for (i in 0 until layout.lineCount) {
            assertFalse(amount, layout.isLineEllipsized(i))
            assertTrue("$amount starts outside line $i", layout.getLineLeft(i) >= -1f)
            assertTrue("$amount ends outside line $i", layout.getLineRight(i) <= layout.size.width + 1f)
        }
        val start = layout.layoutInput.text.text.indexOf(token)
        assertTrue(amount, start >= 0)
        val row = layout.getLineForOffset(start + 1)
        assertFalse(amount, layout.isLineEllipsized(row))
        for (offset in start + 1..start + token.length - 2) {
            assertEquals(amount, row, layout.getLineForOffset(offset))
            if (layout.layoutInput.text.text[offset] == ' ') continue
            val box = layout.getBoundingBox(offset)
            assertTrue("$amount $box", box.width > 0f && box.left >= -1f &&
                box.right <= layout.size.width + 1f && box.top >= -1f && box.bottom <= layout.size.height + 1f)
        }
    }

    @Test fun cashChangeArabic() = change(AppLanguage.AR)
    @Test fun cashChangeEnglish() = change(AppLanguage.EN)

    private fun change(lang: AppLanguage) {
        val full = sale(lang).copy(cashInputText = "200.00")
        assertEquals(0, full.changeDueExact.compareTo(BigDecimal("28.00")))
        assertNull(full.partialSaleReview())
        rule.setContent {
            SmallTraderTheme(darkTheme = false, isRtl = lang.isRtl) {
                Surface(Modifier.fillMaxSize()) {
                    CashPaymentScreen(full, onSetExactAmount = {}, onUpdateCashText = {},
                        onAssignCustomer = {}, onSelectDenomination = {},
                        onCompleteSale = { error("No sale expected") },
                        onCompletePartialSale = { error("No partial sale expected") })
                }
            }
        }
        rule.onNodeWithTag("review_partial_payment").assertDoesNotExist()
        rule.onNodeWithTag("partial_payment_status").assertDoesNotExist()
        val amount = rule.onNodeWithTag("payment_change_due_text", useUnmergedTree = true)
        amount.performScrollTo()
        inspect(amount, "28.00")
        rule.onNodeWithText(lang.tr("أرجع للزبون", "Give back")).assertIsDisplayed()
        val complete = rule.onNodeWithTag("complete_sale_button").assertIsEnabled().assertIsDisplayed()
        assertEquals(complete.getUnclippedBoundsInRoot(), complete.getBoundsInRoot())
        capture("match-" + lang.code + "-390dp-change")
    }

    @Test fun invoiceMatchArabic() = throughReview(AppLanguage.AR)
    @Test fun invoiceMatchEnglish() = throughReview(AppLanguage.EN)

    // The three real screens share the standard synthetic 172 / 100 / 72 example.
    // Only navigation and completion callbacks are local to this test host.
    private fun throughReview(lang: AppLanguage) {
        // Match ShortWindowLayoutTest. Lazy-list prefetch measures the frame budget
        // against System.nanoTime(), but the Robolectric frame clock starts at zero.
        val delta = System.nanoTime() - android.os.SystemClock.elapsedRealtimeNanos()
        if (delta > 0) org.robolectric.shadows.ShadowSystemClock.advanceBy(java.time.Duration.ofNanos(delta))
        val base = sale(lang)
        val normal = base.copy(products = base.basket.map { it.product })
        assertEquals(0, normal.calculatedDiscountExact.signum())
        assertEquals(0, normal.basketNetTotalExact.compareTo(BigDecimal("172.00")))
        val review = requireNotNull(normal.partialSaleReview())
        assertEquals(0, review.cash.compareTo(BigDecimal("100.00")))
        assertEquals(0, review.due.compareTo(BigDecimal("72.00")))
        val stage = mutableStateOf(0)
        val submitted = mutableListOf<PartialSaleReview>()
        rule.setContent {
            SmallTraderTheme(darkTheme = false, isRtl = lang.isRtl) {
                Surface(Modifier.fillMaxSize()) {
                    when (stage.value) {
                        0 -> NewSaleScreen(normal, {}, {}, {}, {}, {}, {}, {}, {}, { stage.value = 1 })
                        1 -> InvoiceReviewScreen(normal, {}, {}, {}, {}, {}, {}, {}, {}, { stage.value = 2 })
                        else -> CashPaymentScreen(normal, onSetExactAmount = {}, onUpdateCashText = {},
                            onAssignCustomer = {}, onSelectDenomination = {},
                            onCompleteSale = { error("Unexpected full sale") },
                            onCompletePartialSale = { submitted.add(it) })
                    }
                }
            }
        }
        val prefix = "match-" + lang.code + "-390dp-"
        fun invoke(tag: String) {
            val action = rule.onNodeWithTag(tag).assertIsDisplayed().assertIsEnabled()
                .assertHeightIsAtLeast(48.dp).assertWidthIsAtLeast(48.dp)
            assertEquals(tag, action.getUnclippedBoundsInRoot(), action.getBoundsInRoot())
            action.performTouchInput { click() }
            rule.waitForIdle()
        }
        capture(prefix + "catalog")
        invoke("toggle_basket_drawer_button")
        capture(prefix + "basket")
        invoke("review_invoice_button")
        rule.onNodeWithTag("invoice_review_screen").assertIsDisplayed()
        capture(prefix + "invoice")
        // The initial English viewport can end halfway through the third row.
        // Start on the item list and drag it, leaving the footer available.
        rule.onNodeWithTag("invoice_review_screen").performTouchInput {
            swipe(start = center.copy(y = height * 0.65f), end = center.copy(y = height * 0.36f), durationMillis = 650)
        }
        rule.mainClock.advanceTimeBy(400)
        rule.waitForIdle()
        val line = normal.basket.last().lineId
        val item = "invoice_line_$line"
        val row = rule.onNodeWithTag(item, useUnmergedTree = true).assertIsDisplayed()
        assertEquals(item, row.getUnclippedBoundsInRoot(), row.getBoundsInRoot())
        for (tag in listOf("inc_line_$line", "dec_line_$line")) {
            val control = rule.onNodeWithTag(tag).assertIsDisplayed().assertIsEnabled()
                .assertWidthIsAtLeast(48.dp).assertHeightIsAtLeast(48.dp)
            assertEquals(tag, control.getUnclippedBoundsInRoot(), control.getBoundsInRoot())
        }
        for (amount in listOf("18.00", "36.00")) {
            inspect(rule.onNode(
                hasAnyAncestor(hasTestTag(item)) and hasText(amount, substring = true), useUnmergedTree = true
            ), amount)
        }
        capture(prefix + "invoice-end")
        invoke("proceed_to_cash_payment_button")
        inspect(rule.onNodeWithTag("payment_total_due_text", useUnmergedTree = true), "172.00")
        rule.onNodeWithTag("partial_payment_status").assertIsDisplayed()
            .assertTextContains("72.00\u00A0₪", substring = true)
        rule.onNodeWithTag("complete_sale_button").assertDoesNotExist()
        capture(prefix + "cash")
        invoke("review_partial_payment")
        assertTrue(submitted.isEmpty())
        capture(prefix + "confirm", dialog = true)
        for (amount in listOf("172.00", "100.00", "72.00")) {
            val node = rule.onNode(hasAnyAncestor(isDialog()) and
                hasText("\u2066$amount ₪\u2069", substring = true), useUnmergedTree = true)
            inspect(node, amount)
        }
        invoke("confirm_partial_payment")
        rule.runOnIdle { assertEquals(listOf(review), submitted) }
    }
}
