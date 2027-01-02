<style>
    /* Browser only. Keep paper layout rules out of mPDF's CSS parser. */
    body { overflow-wrap: anywhere; }
    html [dir="ltr"] { unicode-bidi: isolate; font-variant-numeric: tabular-nums; }
    .company-logo { max-width: min(100%, 170px); }
    .header-banner table, .totals-table { table-layout: fixed; }
    @media screen {
        body { max-width: 210mm; margin: 0 auto; font-size: 1rem; line-height: 1.55; }
        .identity-box, .terms-block, .notes-block, .reversal-block,
        table.data-table td, table.data-table th, table.totals-table td { font-size: 0.9375rem; }
        .status-badge, .decorative-footer, table.totals-table tr.base-amount-row td { font-size: 0.875rem; }
        table.totals-table tr.grand-total-row td { font-size: 1.125rem; }
        .print-controls { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 16px; }
        .print-controls button, .print-controls a {
            display: inline-flex; align-items: center; box-sizing: border-box; min-height: 44px;
            padding: 6px 16px; border: none; border-radius: 12px;
            font: inherit; font-weight: bold; color: #113da3; background: #d9e7ff; cursor: pointer;
        }
        .print-controls button { background: #194fc9; color: #fff; }
        .print-controls :focus-visible, .preview-table:focus-visible { outline: 2px solid #113da3; outline-offset: 2px; }
        .preview-table { overflow-x: auto; }
        table.totals-table tr.grand-total-row td { color: #fff; background: #102e50; }
        .preview-table table.data-table { table-layout: auto; }
        .preview-table table.data-table td.number, .preview-table td.date { overflow-wrap: normal; white-space: nowrap; }
    }
    @media screen and (max-width: 48rem) {
        .preview-table table.data-table th { width: auto !important; }
        .preview-table table.data-table th, .preview-table table.data-table td { padding: 6px 4px; }
        .preview-table table.data-table td:first-child { min-width: 5em; }
    }
    /* Keep statement edges and receipt amounts inside the printable area. */
    @page { margin: 8mm; }
    @media print and (max-width: 30rem) {
        @page { margin: 3mm; }
    }
    @media print {
        .preview-table { display: contents; }
        .header-banner, .header-banner td, .header-banner span, table.data-table th { color: #112543 !important; background: #e2eaf4 !important; }
    }
    @media (max-width: 30rem) {
        .header-table, .header-table tbody, .header-table tr, .header-table td,
        .header-banner table, .header-banner tbody, .header-banner tr, .header-banner td {
            display: block; box-sizing: border-box; width: 100% !important; text-align: start !important;
        }
        .header-table td + td { margin-top: 6px; }
        /* Use the same rows and values on narrow receipt paper and phones. */
        .receipt-lines, .receipt-lines tbody, .receipt-lines tr, .receipt-lines td { display: block; }
        .receipt-lines thead { position: absolute; width: 1px; height: 1px; clip-path: inset(50%); overflow: hidden; }
        .receipt-lines tr { border-bottom: 1px solid #cbd5e1; padding-block: 6px; }
        .preview-table table.receipt-lines td, .preview-table table.receipt-lines td.number {
            padding: 2px 0; white-space: normal; overflow-wrap: anywhere; border: none;
        }
        .receipt-lines td[data-label]::before {
            content: attr(data-label); display: block; font-weight: normal; color: #455c76; font-size: 0.9em;
        }
        html[dir="rtl"] .receipt-lines td[data-label]::before { direction: rtl; }
        table.totals-table td { width: 50% !important; padding: 5px 3px; }
    }
</style>
