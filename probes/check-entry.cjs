module.exports = async function checkEntry(page, name, lang) {
    const { width, height } = page.viewportSize()
    if (!['sale', 'purchase'].includes(name) || width !== 320 || height !== 720) return
    return page.evaluate(({ name, lang }) => {
        const purchase = name === 'purchase'
        const expected = purchase ? ['Confirm purchase', 'اعتماد فاتورة الشراء'] : ['Confirm invoice', 'اعتماد الفاتورة']
        const bar = document.querySelector('[data-mobile-actions]')
        const top = document.querySelector('.app-topbar').getBoundingClientRect().bottom
        const bottom = bar.getBoundingClientRect().top
        function check(el, label, inBar = false, target = 0) {
            const rect = el?.getBoundingClientRect()
            if (!rect || !rect.width || !rect.height || rect.left < 0 || rect.right > innerWidth ||
                rect.top < (inBar ? bottom : top) || rect.bottom > (inBar ? innerHeight : bottom) ||
                rect.height < target || rect.width < target || getComputedStyle(el).visibility !== 'visible' ||
                !el.contains(document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2))) {
                throw new Error(JSON.stringify({ name, lang, label, rect, top, bottom }))
            }
        }
        const rows = document.querySelectorAll('[data-document-row]')
        const count = document.querySelector('[data-entry-count] bdi')
        check(count, 'line count')
        if (rows.length !== 3 || count.textContent.trim() !== '3') throw Error('Wrong line count')
        for (const selector of ['.line-quantity input', '.line-price input', '.line-unit select', '.line-total bdi']) {
            const el = rows[0].querySelector(selector)
            check(el, selector, false, selector.endsWith('bdi') ? 0 : 48)
            if (selector.endsWith('bdi') && ((el.clientWidth > 0 && el.scrollWidth > el.clientWidth + 1) || !/\d/.test(el.textContent))) throw Error('Missing or clipped net')
        }
        for (const button of rows[0].querySelectorAll('[data-touch-stepper] button')) check(button, 'step', false, 44)
        const confirm = bar.querySelector('[data-mobile-confirm]')
        check(confirm, 'confirm', true, 44)
        check(bar.querySelector('button[data-row-mutation-action]:not([data-mobile-confirm])'), 'draft', true, 44)
        check(bar.querySelector('[data-mobile-total] bdi'), 'total', true)
        if (confirm.innerText.trim() !== expected[Number(lang === 'ar')]) throw Error('Incorrect entry action')
        if (purchase) {
            check(bar.querySelector('#purchase-confirm-hint'), 'stock warning', true)
            if (confirm.getAttribute('aria-describedby') !== 'purchase-confirm-hint') throw Error('Unlinked warning')
        }
        if (document.documentElement.scrollWidth > innerWidth) throw Error('Horizontal overflow')
    }, { name, lang })
}

module.exports.reach = async function reach(page, options) {
    await page.evaluate(async ({ amount, balance, buy, percent, lang }) => {
        await document.fonts.ready
        const bar = document.querySelector('[data-mobile-actions]')
        const confirm = bar.querySelector('[data-mobile-confirm]')
        const warning = bar.querySelector('#purchase-confirm-hint')
        async function center(el) {
            el.scrollIntoView({ block: 'center', behavior: 'instant' })
            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))
        }
        function visible(el, label, min = 1) {
            const r = el.getBoundingClientRect()
            const hit = (x, y) => el.contains(document.elementFromPoint(x, y))
            if (r.left < 0 || r.right > innerWidth || r.top < 0 || r.bottom > innerHeight ||
                r.width < min || r.height < min || !el.innerText.trim() && !el.value ||
                el.clientWidth && el.scrollWidth > el.clientWidth + 1 ||
                ![0.1, 0.5, 0.9].every(y => hit(r.left + r.width / 2, r.top + y * r.height))) {
                throw Error(JSON.stringify({ buy, lang, percent, label, rect: r.toJSON() }))
            }
        }
        const input = document.querySelector(amount)
        input.focus()
        await center(input)
        if (document.activeElement !== input) throw Error('Payment focus lost')
        visible(input, 'payment', 44)
        visible(document.querySelector(balance), 'balance with payment')
        input.blur()
        for (const [el, label, min] of [
            [bar.querySelector('[data-mobile-total] bdi'), 'total', 1],
            [bar.querySelector('button[data-row-mutation-action]:not([data-mobile-confirm])'), 'draft', 44],
            [confirm, 'confirm', 44],
        ]) {
            if (min === 44) {
                if (el.matches(':disabled, [aria-disabled="true"]')) throw Error(label + ' disabled')
                el.focus()
            }
            await center(el)
            if (min === 44 && document.activeElement !== el) throw Error(label + ' focus lost')
            visible(el, label, min)
        }
        if (buy) {
            await center(warning)
            visible(warning, 'stock warning')
            if (confirm.getAttribute('aria-describedby') !== warning.id) throw Error('Unlinked stock warning')
        }
    }, options)
    console.log('ENTRY-REACH', JSON.stringify(options))
}
