// Map to the current SmallTraderTheme. Deliberately no runtime or dependency changes.
package com.example.ui.theme

import androidx.compose.ui.graphics.Color
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp

internal object InkJade {
    val fieldRadius = 12.dp
    val panelRadius = 16.dp
    val dialogRadius = 18.dp
    val touchMin = 48.dp
    val body = 16.sp
    val label = 15.sp
    val section = 19.sp
    val title = 24.sp
    val total = 32.sp

    class Palette(dark: Boolean) {
        val nav = if (dark) Color(0xFF09192D) else Color(0xFF102440)
        val navHover = if (dark) Color(0xFF193556) else Color(0xFF203B5D)
        val navText = if (dark) Color(0xFFE0EBFA) else Color(0xFFE0EBFA)
        val navHeading = if (dark) Color(0xFFADBFDB) else Color(0xFFADBFDB)
        val navSelected = if (dark) Color(0xFF2558D8) else Color(0xFF2558D8)
        val navIcon = if (dark) Color(0xFFBCD2EB) else Color(0xFFBCD2EB)
        val brandMark = if (dark) Color(0xFF63E1C7) else Color(0xFF64E0C2)
        val canvas = if (dark) Color(0xFF0B1728) else Color(0xFFE3EBF4)
        val paper = if (dark) Color(0xFF14263C) else Color(0xFFFFFFFF)
        val tray = if (dark) Color(0xFF1D344F) else Color(0xFFEDF3FA)
        val band = if (dark) Color(0xFF233F5E) else Color(0xFFD9E5F3)
        val balanceHeader = if (dark) Color(0xFF233F5E) else Color(0xFFD4E2F1)
        val field = if (dark) Color(0xFF304B6A) else Color(0xFFE4EDF8)
        val divider = if (dark) Color(0xFF334C68) else Color(0xFFDBE4EF)
        val ink = if (dark) Color(0xFFF4F8FF) else Color(0xFF112543)
        val secondary = if (dark) Color(0xFFC1D2E8) else Color(0xFF455C76)
        val placeholder = if (dark) Color(0xFFD5E4F7) else Color(0xFF445D79)
        val primary = if (dark) Color(0xFFA6C6FF) else Color(0xFF194FC9)
        val primaryPressed = if (dark) Color(0xFFC0D6FF) else Color(0xFF113DA3)
        val onPrimary = if (dark) Color(0xFF0B2449) else Color(0xFFFFFFFF)
        val selection = if (dark) Color(0xFF224878) else Color(0xFFD9E7FF)
        val onSelection = if (dark) Color(0xFFE4F0FF) else Color(0xFF153E8C)
        val focus = if (dark) Color(0xFFA6C6FF) else Color(0xFF194FC9)
        val focusInverse = if (dark) Color(0xFFFFBD48) else Color(0xFFFFBD48)
        val sales = if (dark) Color(0xFF07594F) else Color(0xFF00645B)
        val salesEdge = if (dark) Color(0xFF00645B) else Color(0xFF087E74)
        val onSales = if (dark) Color(0xFFFFFFFF) else Color(0xFFFFFFFF)
        val purchases = if (dark) Color(0xFF193F76) else Color(0xFFCFDEFC)
        val onPurchases = if (dark) Color(0xFFDAE8FF) else Color(0xFF113474)
        val receivable = if (dark) Color(0xFF513815) else Color(0xFFFFE3AD)
        val onReceivable = if (dark) Color(0xFFFFE9C4) else Color(0xFF603600)
        val paid = if (dark) Color(0xFF103F37) else Color(0xFFD2F3E5)
        val onPaid = if (dark) Color(0xFF93E8C7) else Color(0xFF075E43)
        val partial = if (dark) Color(0xFF563A15) else Color(0xFFFFEBC5)
        val onPartial = if (dark) Color(0xFFFFE0A1) else Color(0xFF774200)
        val unpaid = if (dark) Color(0xFF382754) else Color(0xFFEAE5FB)
        val onUnpaid = if (dark) Color(0xFFE7D9FF) else Color(0xFF553589)
        val destructive = if (dark) Color(0xFF992338) else Color(0xFFA12532)
        val disabled = if (dark) Color(0xFF293D57) else Color(0xFFDDE5EF)
        val onDisabled = if (dark) Color(0xFFB8CAE0) else Color(0xFF4A6079)
        val fieldHover = if (dark) Color(0xFF37577B) else Color(0xFFD5E4F7)
        val fieldInk = if (dark) Color(0xFFF4F8FF) else Color(0xFF112543)
        val fieldIcon = if (dark) Color(0xFFE1EFFF) else Color(0xFF365576)
        val fieldFocus = if (dark) Color(0xFFC4E6FF) else Color(0xFF153F70)
        val onFieldFocus = if (dark) Color(0xFF102440) else Color(0xFFFFFFFF)
        val fieldFocusHint = if (dark) Color(0xFF304761) else Color(0xFFDBE9FA)
        val fieldFocusIcon = if (dark) Color(0xFF193556) else Color(0xFFDBEEFF)
        val caret = if (dark) Color(0xFF153F70) else Color(0xFFFFDD87)
        val textSelection = if (dark) Color(0xFF153F70) else Color(0xFFFFDC86)
        val onTextSelection = if (dark) Color(0xFFFFFFFF) else Color(0xFF102440)
        val fieldDisabled = if (dark) Color(0xFF23354A) else Color(0xFFEEF1F6)
        val onFieldDisabled = if (dark) Color(0xFFAEC3DD) else Color(0xFF526781)
        val error = if (dark) Color(0xFF562633) else Color(0xFFFFE0E3)
        val onError = if (dark) Color(0xFFFFD5D8) else Color(0xFFA12532)
        val rowAlt = if (dark) Color(0xFF192F4A) else Color(0xFFF3F7FB)
        val rowOver = if (dark) Color(0xFF20416A) else Color(0xFFE1EDFC)
        val rowHeader = if (dark) Color(0xFF223B5C) else Color(0xFFDCE7F3)
        val onRowHeader = if (dark) Color(0xFFD6E7FF) else Color(0xFF314C6D)
        val overlayTitle = if (dark) Color(0xFF223B5C) else Color(0xFFE6EEF8)
        val total = if (dark) Color(0xFF0D2037) else Color(0xFF102E50)
        val onTotal = if (dark) Color(0xFFFFFFFF) else Color(0xFFFFFFFF)
        val totalCaption = if (dark) Color(0xFFDAEAFF) else Color(0xFFDAEAFF)
        val balance = if (dark) Color(0xFF103F37) else Color(0xFFD6F1E9)
        val onBalance = if (dark) Color(0xFF93E8C7) else Color(0xFF07564C)
        val paymentTray = if (dark) Color(0xFF1A2D45) else Color(0xFFF6F9FD)
        val stepper = if (dark) Color(0xFF244265) else Color(0xFFE3EBF6)
        val phoneAction = if (dark) Color(0xFF70E6C8) else Color(0xFF70E6C8)
        val onPhoneAction = if (dark) Color(0xFF092C42) else Color(0xFF092C42)
        val onDestructive = if (dark) Color(0xFFFFFFFF) else Color(0xFFFFFFFF)
        val onNavSelected = if (dark) Color(0xFFFFFFFF) else Color(0xFFFFFFFF)
    }
    val light = Palette(false)
    val dark = Palette(true)
    fun palette(darkTheme: Boolean) = if (darkTheme) dark else light

    data class FieldPaint(val background: Color, val text: Color, val hint: Color, val icon: Color)
    fun fieldPaint(p: Palette, enabled: Boolean, focused: Boolean, invalid: Boolean, hovered: Boolean = false) = when {
        !enabled -> FieldPaint(p.fieldDisabled, p.onFieldDisabled, p.onFieldDisabled, p.onFieldDisabled)
        focused -> FieldPaint(p.fieldFocus, p.onFieldFocus, p.fieldFocusHint, p.fieldFocusIcon)
        invalid -> FieldPaint(p.error, p.onError, p.onError, p.onError)
        else -> FieldPaint(if (hovered) p.fieldHover else p.field, p.fieldInk, p.placeholder, p.fieldIcon)
    }
}
