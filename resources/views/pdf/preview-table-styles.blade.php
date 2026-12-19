<style>
    @media screen {
        .preview-table { overflow-x: auto; }
        .preview-table:focus-visible { outline: 2px solid #1e3a8a; outline-offset: 2px; }
        .preview-table table.data-table { table-layout: auto; }
        .preview-table table.data-table td.number { overflow-wrap: normal; }
    }

    @media screen and (max-width: 48rem) {
        /* Let the headings and amounts set the minimum widths instead of the paper proportions. */
        .preview-table table.data-table th { width: auto !important; }
        .preview-table table.data-table th,
        .preview-table table.data-table td { padding: 6px 2px; }
    }

    @media print {
        .preview-table { display: contents; }
    }
</style>
