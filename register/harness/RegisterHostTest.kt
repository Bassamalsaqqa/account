package com.example

import android.content.Context
import android.graphics.Bitmap
import android.graphics.Canvas
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import androidx.activity.ComponentActivity
import androidx.compose.runtime.*
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.*
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.unit.LayoutDirection
import com.example.model.AppLanguage
import com.example.ui.navigation.AppLaunchTarget
import com.example.ui.navigation.AppLaunchTargetResolver
import com.example.ui.AuthenticatedTraderApp
import com.example.ui.ObserveTraderConnectivity
import com.example.ui.staff.*
import com.example.ui.theme.MyApplicationTheme
import com.example.ui.theme.SmallTraderTheme
import com.example.ui.theme.TraderTheme
import com.example.viewmodel.TraderViewModel
import java.io.File
import org.junit.Assert.*
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode
import org.robolectric.shadow.api.Shadow
import org.robolectric.shadows.ShadowConnectivityManager
import org.robolectric.shadows.ShadowNetwork
import org.robolectric.shadows.ShadowNetworkCapabilities

internal fun captureRegister(activity: ComponentActivity, name: String) {
    val output = System.getenv("TRADER_VISUAL_OUTPUT_DIR") ?: return
    val view = activity.window.decorView
    val frame = Bitmap.createBitmap(view.width, view.height, Bitmap.Config.ARGB_8888)
    try {
        view.draw(Canvas(frame))
        File(output, "register-$name.png").outputStream().use {
            check(frame.compress(Bitmap.CompressFormat.PNG, 100, it))
        }
    } finally {
        frame.recycle()
    }
}

@RunWith(RobolectricTestRunner::class)
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [35], qualifiers = "w360dp-h760dp-port-xhdpi")
class RegisterHostTest {
    @get:Rule val rule = createAndroidComposeRule<ComponentActivity>()

    @Test fun launcherPolicyForCurrentShellFlags() {
        for (debug in listOf(false, true)) for (staff in listOf(false, true)) {
            fun resolve(origin: String) = AppLaunchTargetResolver.resolve(
                isDebug = debug, staffReadWorkspace = staff, configuredOrigin = origin,
                demoModeOptIn = false, fullShell = true)
            assertEquals(AppLaunchTarget.FULL_SHELL, resolve("https://shop.example.invalid"))
            assertEquals(AppLaunchTarget.UNCONFIGURED, resolve(""))
            assertEquals(AppLaunchTarget.UNCONFIGURED, resolve("unconfigured"))
        }
    }

    @Test fun emailArabic() = email(AppLanguage.AR)
    @Test fun emailEnglish() = email(AppLanguage.EN)
    private fun email(lang: AppLanguage) {
        var submits = 0
        val state = StaffWorkspaceUiState(phase = StaffWorkspacePhase.SIGN_IN, language = lang)
        rule.setContent {
            SmallTraderTheme(darkTheme = false, isRtl = lang.isRtl) {
                StaffSignInScreen(state, { _, _, _ -> submits++ }, {}, {})
            }
        }
        val editor = rule.onNode(hasTestTag("staff_signin_email_input") and hasSetTextAction())
            .assertIsDisplayed().assertIsEnabled().assertIsNotFocused()
        val password = rule.onNodeWithTag("staff_signin_password_input")
        fun read(n: SemanticsNodeInteraction) =
            n.fetchSemanticsNode().config[SemanticsProperties.EditableText].text
        assertEquals("", read(editor))
        assertEquals("", read(password))
        rule.onNodeWithText(lang.tr("البريد الإلكتروني", "Email address")).assertIsDisplayed()
        rule.runOnIdle { captureRegister(rule.activity, "empty-email-" + lang.code) }
        editor.performTouchInput { click() }.assertIsFocused()
        val sample = "test+01@example.invalid"
        editor.performTextInput(sample)
        assertEquals(sample, read(editor))
        editor.performTextReplacement("other@example.invalid")
        assertEquals("other@example.invalid", read(editor))
        editor.performImeAction()
        password.assertIsFocused()
        assertEquals("", read(password))
        assertEquals(0, submits)
    }

    @Test fun unconfiguredStaffArabic() = unconfigured(AppLanguage.AR, false)
    @Test fun unconfiguredStaffEnglish() = unconfigured(AppLanguage.EN, false)
    @Test fun unconfiguredFullArabic() = unconfigured(AppLanguage.AR, true)
    @Test fun unconfiguredFullEnglish() = unconfigured(AppLanguage.EN, true)
    private fun unconfigured(lang: AppLanguage, full: Boolean) {
        val prefs = rule.activity.getSharedPreferences("display", Context.MODE_PRIVATE)
        check(prefs.edit().putString("language", lang.code).commit())
        assertFalse(BuildConfig.OFFLINE_OWNER_PILOT)
        rule.setContent {
            if (full) AuthenticatedTraderApp(configuredOrigin = "")
            else StaffWorkspaceApp(configuredOrigin = "")
        }
        rule.onNodeWithTag("staff_unconfigured_screen").assertIsDisplayed()
        rule.onNodeWithText(lang.tr("مساحة استعلام الموظفين غير مهيأة", "Staff Workspace Unconfigured")).assertIsDisplayed()
        rule.onNodeWithTag("staff_signin_email_input").assertDoesNotExist()
        rule.onNodeWithTag("new_sale_screen").assertDoesNotExist()
        rule.onNodeWithText(lang.tr("فتح المبيعات دون اتصال", "Open offline sales")).assertDoesNotExist()
        val group = if (full) "full" else "staff"
        rule.runOnIdle { captureRegister(rule.activity, "unconfigured-" + group + "-" + lang.code) }
    }

    @Test fun legacyWrapperIsRtlInLightAndDark() {
        var night by mutableStateOf(false)
        var actual: Pair<LayoutDirection, Boolean>? = null
        rule.setContent {
            MyApplicationTheme(darkTheme = night) {
                val observed = LocalLayoutDirection.current to TraderTheme.palette.dark
                SideEffect { actual = observed }
            }
        }
        rule.runOnIdle {
            assertEquals(LayoutDirection.Rtl to false, actual)
            night = true
        }
        rule.runOnIdle { assertEquals(LayoutDirection.Rtl to true, actual) }
    }

    @Test fun connectivityTracksOnlyTheCurrentNetworkAndDisposesBothScopes() {
        val app = rule.activity.applicationContext
        val manager = app.getSystemService(ConnectivityManager::class.java)
        val shadow = Shadow.extract<ShadowConnectivityManager>(manager)
        val original = shadow.networkCallbacks.toSet()
        val first = TraderViewModel()
        val second = TraderViewModel()
        var observed by mutableStateOf<TraderViewModel?>(first)
        rule.setContent { observed?.let { ObserveTraderConnectivity(it) } }
        val network1 = ShadowNetwork.newInstance(901)
        val network2 = ShadowNetwork.newInstance(902)
        val valid = ShadowNetworkCapabilities.newInstance()
        Shadow.extract<ShadowNetworkCapabilities>(valid).addCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED)
        val unknown = ShadowNetworkCapabilities.newInstance()
        val initial = rule.runOnIdle { (shadow.networkCallbacks - original).single() }
        rule.runOnIdle {
            initial.onAvailable(network1)
            initial.onCapabilitiesChanged(network1, unknown)
            assertTrue(first.uiState.value.isNetworkOffline)
            initial.onCapabilitiesChanged(network1, valid)
            assertFalse(first.uiState.value.isNetworkOffline)
            initial.onAvailable(network2)
            assertTrue(first.uiState.value.isNetworkOffline)
            initial.onCapabilitiesChanged(network2, valid)
            initial.onLost(network1)
            assertFalse(first.uiState.value.isNetworkOffline)
            initial.onLost(network2)
            assertTrue(first.uiState.value.isNetworkOffline)
            observed = second
        }
        val next = rule.runOnIdle { (shadow.networkCallbacks - original).single() }
        rule.runOnIdle {
            assertNotSame(initial, next)
            initial.onAvailable(network1)
            initial.onCapabilitiesChanged(network1, valid)
            assertTrue(first.uiState.value.isNetworkOffline)
            next.onAvailable(network2)
            next.onCapabilitiesChanged(network2, valid)
            assertFalse(second.uiState.value.isNetworkOffline)
            observed = null
        }
        rule.runOnIdle {
            assertEquals(original, shadow.networkCallbacks.toSet())
            next.onLost(network2)
            assertFalse(second.uiState.value.isNetworkOffline)
        }
    }
}
