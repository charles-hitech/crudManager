{{-- Shared Preview Modal — included by invoices, orders, inventory, payment-sync pages.
     The page's own JS binds .btn-preview click events and populates these elements. --}}
<div class="modal fade" id="previewModal" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-labelledby="pvTitle" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header bg-light py-2">
        <h5 class="modal-title" id="pvTitle">Record Preview</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">

        <div class="mb-3" id="pvSummary"></div>

        <div class="card mb-3">
          <div class="card-header py-2 fw-semibold small"><i class="bi bi-arrow-repeat me-1"></i> Sync Status / Error</div>
          <div class="card-body py-2" id="pvSync"></div>
        </div>

        <div class="card mb-3">
          <div class="card-header py-2 fw-semibold small"><i class="bi bi-list-ul me-1"></i> Line Items (from ERPLY raw data)</div>
          <div class="card-body p-0 table-responsive" id="pvLines"></div>
        </div>

        <div class="card mb-3" id="pvPaymentsCard" style="display:none;">
          <div class="card-header py-2 fw-semibold small"><i class="bi bi-credit-card me-1"></i> Payment History</div>
          <div class="card-body p-0 table-responsive" id="pvPayments"></div>
        </div>

        <div class="card">
          <div class="card-header py-2 d-flex justify-content-between align-items-center">
            <span class="fw-semibold small"><i class="bi bi-braces me-1"></i> Raw ERPLY Data</span>
            <button class="btn btn-sm btn-outline-secondary py-0"
                onclick="navigator.clipboard.writeText(document.getElementById('pvRaw').textContent).then(function(){this.textContent='Copied!';}.bind(this))">
                Copy
            </button>
          </div>
          <div class="card-body p-0">
            <pre id="pvRaw" class="m-0 p-3 bg-dark text-light rounded-bottom"
                 style="max-height:320px;overflow:auto;font-size:0.78rem;white-space:pre;"></pre>
          </div>
        </div>

      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>
