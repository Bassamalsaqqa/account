package com.example

import android.content.res.Configuration
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.test.*
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModelProvider
import com.example.model.AppLanguage
import com.example.ui.screens.NewSaleScreen
import com.example.ui.theme.SmallTraderTheme
import com.example.viewmodel.TraderViewModel
import java.math.BigDecimal
import org.junit.Assert.*
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.RuntimeEnvironment
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [35], qualifiers = "w360dp-h760dp-port-mdpi")
class RegisterRotationTest {
    @get:Rule val rule = createAndroidComposeRule<ComponentActivity>()

    @Test fun configurationArabic() = turn(AppLanguage.AR)
    @Test fun configurationEnglish() = turn(AppLanguage.EN)
    private fun turn(lang: AppLanguage) {
        val scenario = rule.activityRule.scenario
        lateinit var current: ComponentActivity
        lateinit var retained: TraderViewModel
        var reviews = 0

        fun mount() {
            scenario.onActivity { activity ->
                current = activity
                retained = ViewModelProvider(activity)[TraderViewModel::class.java]
                reviews = 0
                activity.setContent {
                    val ui by retained.uiState.collectAsState()
                    SmallTraderTheme(isRtl = ui.language.isRtl) {
                        NewSaleScreen(ui, retained::updateSearchQuery, {}, {}, {}, {}, {}, {}, {}, { reviews++ },
                            onIncrementLine = retained::incrementBasketLine)
                    }
                }
            }
            rule.waitForIdle()
        }

        mount()
        val model = retained
        val oil = model.uiState.value.products.first { it.id == "p_olive_oil" }
        val spice = model.uiState.value.products.first { it.id == "p_zaatar_jenin" }
        val query = spice.name(lang)
        rule.runOnIdle {
            model.setLanguage(lang)
            model.addProductToBasket(oil, 1)
            model.addProductToBasket(spice, 2)
        }
        val original = model.uiState.value.basket.last()
        fun action(tag: String) = rule.onNodeWithTag(tag, useUnmergedTree = true)
            .assertIsDisplayed().assertHasClickAction().assertIsEnabled()
            .assertHeightIsAtLeast(48.dp).assertWidthIsAtLeast(48.dp)
            .also { assertEquals(it.getUnclippedBoundsInRoot(), it.getBoundsInRoot()) }
        rule.onNodeWithTag("product_search_input").performTextReplacement(query)
        action("toggle_basket_drawer_button").performTouchInput { click() }
        val step = "basket_inc_" + spice.id
        action(step).performTouchInput { click() }
        fun verify(phase: String, orientation: Int) {
            val host = current
            assertSame(model, retained)
            assertEquals(orientation, host.resources.configuration.orientation)
            action(step)
            val review = action("review_invoice_button")
            rule.runOnIdle {
                assertEquals(lang, model.uiState.value.language)
                assertEquals(query, model.uiState.value.searchQuery)
                assertEquals(2, model.uiState.value.basket.size)
                val last = model.uiState.value.basket.last()
                assertEquals(original.lineId, last.lineId)
                assertEquals(0, (original.quantity + BigDecimal.ONE).compareTo(last.quantity))
                captureRegister(host, "turn-" + phase + "-" + lang.code)
            }
            review.performTouchInput { click() }
            rule.runOnIdle { assertEquals(1, reviews) }
        }
        verify("before", Configuration.ORIENTATION_PORTRAIT)
        fun change(qualifiers: String) {
            val old = current
            rule.runOnUiThread { RuntimeEnvironment.setQualifiers(qualifiers) }
            scenario.recreate()
            mount()
            assertNotSame(old, current)
        }
        change("w960dp-h540dp-land-mdpi")
        verify("wide", Configuration.ORIENTATION_LANDSCAPE)
        change("w360dp-h760dp-port-mdpi")
        verify("after", Configuration.ORIENTATION_PORTRAIT)
        action("basket_return_to_products").performTouchInput { click() }
        rule.onNodeWithTag("product_search_input").assertTextContains(query)
    }
}
