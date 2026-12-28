body {
    font-family: dejavusans, sans-serif;
    color: #17253c;
    font-size: 10pt;
    line-height: 1.4;
    padding: 16px;
    margin: 0;
    background: #ffffff;
}
h1 { font-size: 18pt; margin: 0 0 4px 0; color: #17253c; }
h2 { font-size: 14pt; margin: 0 0 6px 0; color: {{ $accentColor }}; }
h3 { font-size: 12pt; margin: 12px 0 6px 0; color: #17253c; }
h4 { font-size: 10pt; margin: 8px 0 4px 0; color: #475467; }
p { margin: 2px 0; }

.header-table { width: 100%; border-collapse: collapse; margin-bottom: 14px; table-layout: fixed; }
.header-table td { border: none; padding: 2px 4px; vertical-align: top; }
.company-logo { max-height: 52px; max-width: 170px; margin-bottom: 6px; }

.status-badge {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 4px;
    font-size: 8.5pt;
    font-weight: bold;
    margin: 4px 0;
}
.status-draft { background: #fff5df; color: #844000; border: 1px solid #f9dfad; }
.status-posted { background: #eaf8f0; color: #12633c; border: 1px solid #b7ebd0; }
.status-void, .status-voided { background: #fff0ee; color: #b42318; border: 1px solid #fecdca; }
.status-reversed { background: #f2f4f7; color: #475467; border: 1px solid #d0d5dd; }
.status-default { background: #f2f4f7; color: #334155; border: 1px solid #e2e8f0; }

.status-quantity-only { background: #e0f2fe; color: #075985; border: 1px solid #bae6fd; }
.identity-box {
    background: #f8fafc;
    border: 1px solid #e4e9f1;
    border-radius: 6px;
    padding: 10px 12px;
    margin-bottom: 14px;
}

table.data-table {
    width: 100%;
    border-collapse: collapse;
    margin: 12px 0;
    table-layout: fixed;
}
table.data-table thead { display: table-header-group; }
table.data-table th {
    background: #eef2f7;
    color: #334155;
    font-weight: bold;
    font-size: 9pt;
    padding: 7px 6px;
    border-bottom: 2px solid #cbd5e1;
    text-align: inherit;
}
table.data-table td {
    padding: 7px 6px;
    border-bottom: 1px solid #e2e8f0;
    font-size: 9.5pt;
    vertical-align: top;
    overflow-wrap: anywhere;
}
table.data-table tr { page-break-inside: avoid; }

body, p, h1, h2, td, th { word-wrap: break-word; }
table { overflow: wrap; }
table.data-table th.number, .number, .money { text-align: right; }
td.number, span.number, .money { direction: ltr; unicode-bidi: embed; }
[dir="rtl"] table.data-table th.number, [dir="rtl"] .number, [dir="rtl"] .money { text-align: left; }
.code, .date { direction: ltr; unicode-bidi: embed; }

table.totals-table {
    width: 100%;
    border-collapse: collapse;
    margin: 12px 0;
    page-break-inside: avoid;
}
table.totals-table td {
    padding: 6px 8px;
    border-bottom: 1px solid #e2e8f0;
}
table.totals-table tr.grand-total-row td {
    border-top: 2px solid #17253c;
    border-bottom: 2px solid #17253c;
    font-size: 11pt;
    font-weight: bold;
    color: #17253c;
    background: #f8fafc;
}
table.totals-table tr.base-amount-row td {
    font-size: 8.5pt;
    color: #475467;
    border-bottom: none;
}

.terms-container {
    margin-top: 16px;
    border-top: 1px solid #e2e8f0;
    padding-top: 10px;
}
.terms-block, .notes-block, .reversal-block {
    margin-bottom: 8px;
    font-size: 8.5pt;
    color: #475467;
}
.terms-block strong, .notes-block strong, .reversal-block strong {
    display: block;
    color: #17253c;
    margin-bottom: 2px;
    font-size: 9pt;
}

.decorative-footer {
    font-size: 8pt;
    color: #475467;
    text-align: center;
    margin-top: 14px;
    border-top: 1px solid #f1f5f9;
    padding-top: 6px;
}

.later-applications-section {
    margin-top: 18px;
    padding: 10px;
    background: #fafbfc;
    border: 1px dashed #cbd5e1;
    border-radius: 6px;
}
.later-applications-section h4 {
    margin: 0 0 6px 0;
    color: #475467;
    font-size: 9pt;
}

.lots-list {
    margin: 4px 0 0 0;
    padding-inline-start: 16px;
    font-size: 8.5pt;
    color: #475467;
}

@media print {
    body { padding: 0; }
    .print-controls { display: none; }
}
