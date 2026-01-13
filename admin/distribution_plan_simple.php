<?php
require_once __DIR__ . '/session.php';
admin_require_login();
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/distribution.php';
require_once __DIR__ . '/includes/header.php';

ensure_distribution_schema($conn);
$rationMap = load_ration_standards($conn);
?>
<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
  <h1 class="h2 text-primary-custom"><i class="fas fa-truck-loading me-2"></i>Distribution Planning (Simple)</h1>
</div>
<div class="card mb-4">
  <div class="card-header"><strong>Plan Inputs</strong></div>
  <div class="card-body">
    <form id="planForm" class="row g-3">
      <div class="col-md-3">
        <label class="form-label">Families / Units *</label>
        <input type="number" min="1" class="form-control" name="families" id="familiesInput" required value="100">
      </div>
      <div class="col-md-9">
        <label class="form-label">Ration Overrides (per family)</label>
        <div class="row g-2">
          <?php foreach ($rationMap as $key=>$val): ?>
          <div class="col-6 col-md-3">
            <div class="input-group input-group-sm">
              <span class="input-group-text text-capitalize"><?php echo htmlspecialchars($key); ?></span>
              <input type="number" step="0.01" min="0" class="form-control ration-override" data-key="<?php echo htmlspecialchars($key); ?>" value="<?php echo htmlspecialchars($val); ?>">
            </div>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="form-text">Adjust per-family ration before computing.</div>
      </div>
      <div class="col-12 d-flex gap-2">
        <button type="button" id="computeBtn" class="btn btn-primary"><i class="fas fa-calculator me-1"></i>Compute Plan</button>
        <button type="button" id="finalizeBtn" class="btn btn-success"><i class="fas fa-check me-1"></i>Finalize & Deduct</button>
      </div>
    </form>
  </div>
</div>
<div id="resultsSection" style="display:none;">
  <div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
      <strong>Computed Requirements</strong>
      <button class="btn btn-sm btn-outline-secondary" id="recomputeBtn"><i class="fas fa-sync me-1"></i>Recompute</button>
    </div>
    <div class="card-body table-responsive">
      <table class="table table-sm table-hover align-middle" id="planTable">
        <thead class="table-light">
          <tr>
            <th>Item</th>
            <th>Inv Cat</th>
            <th>Subcat</th>
            <th>Ration/Family</th>
            <th>Needed Units</th>
            <th>Available Units</th>
            <th>Allocated</th>
            <th>Shortfall</th>
            <th>Remaining</th>
            <th>Cost/Unit</th>
            <th>Allocated Cost</th>
          </tr>
        </thead>
        <tbody></tbody>
      </table>
      <div id="summary" class="mt-3 small"></div>
      <div id="packsSection" class="mt-4" style="display:none;">
        <h6 class="fw-bold mb-2"><i class="fas fa-boxes me-1"></i>Pack Suggestions</h6>
        <table class="table table-sm" id="packsTable">
          <thead class="table-light"><tr><th>Pack</th><th>Type</th><th>Families/Pack</th><th>Packs Needed</th><th>Packs Allocable</th><th>Families Covered</th><th>Coverage %</th></tr></thead>
          <tbody></tbody>
        </table>
      </div>
      <div class="mt-4">
        <button type="button" id="addItemBtn" class="btn btn-outline-primary btn-sm"><i class="fas fa-plus me-1"></i>Add Inventory Item</button>
      </div>
    </div>
  </div>
</div>
<!-- Add Item Modal -->
<div class="modal fade" id="addItemModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="fas fa-plus-circle me-2"></i>Add Item to Plan</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <input type="text" id="invSearch" class="form-control" placeholder="Search inventory items...">
        </div>
        <div class="table-responsive" style="max-height:400px;">
          <table class="table table-sm" id="invTable">
            <thead class="table-light"><tr><th>Name</th><th>Category</th><th>Subcat</th><th>Qty</th><th>Unit</th><th>Unit Size</th><th>Price</th><th></th></tr></thead>
            <tbody></tbody>
          </table>
        </div>
        <hr>
        <form id="addItemForm" class="row g-2">
          <div class="col-md-6">
            <label class="form-label">Selected Item</label>
            <input type="text" class="form-control" id="selectedItemDisplay" readonly>
            <input type="hidden" id="selectedItemId">
          </div>
          <div class="col-md-3">
            <label class="form-label">Ration / Family *</label>
            <input type="number" step="0.01" min="0" class="form-control" id="selectedItemRation" placeholder="e.g. 1.5" required>
          </div>
          <div class="col-md-3 d-flex align-items-end">
            <button type="submit" class="btn btn-primary w-100" id="confirmAddItemBtn" disabled><i class="fas fa-check me-1"></i>Add</button>
          </div>
        </form>
      </div>
    </div>
  </div>
</div>
<!-- Finalize Modal -->
<div class="modal fade" id="finalizeModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="fas fa-clipboard-check me-2"></i>Finalize Distribution</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <p class="mb-3">This will save the plan as an event and optionally deduct stock.</p>
        <div class="form-check">
          <input class="form-check-input" type="checkbox" id="deductChk" checked>
          <label class="form-check-label" for="deductChk">Deduct allocated quantities from inventory now</label>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-success" id="confirmFinalizeBtn">Finalize</button>
      </div>
    </div>
  </div>
</div>
<script>
(function(){
  const computeBtn = document.getElementById('computeBtn');
  const recomputeBtn = document.getElementById('recomputeBtn');
  const resultsSection = document.getElementById('resultsSection');
  const planTableBody = document.querySelector('#planTable tbody');
  const summaryEl = document.getElementById('summary');
  const packsSection = document.getElementById('packsSection');
  const packsTableBody = document.querySelector('#packsTable tbody');
  const addItemBtn = document.getElementById('addItemBtn');
  const addItemModalEl = document.getElementById('addItemModal');
  const invTableBody = document.querySelector('#invTable tbody');
  const invSearch = document.getElementById('invSearch');
  const selectedItemDisplay = document.getElementById('selectedItemDisplay');
  const selectedItemId = document.getElementById('selectedItemId');
  const selectedItemRation = document.getElementById('selectedItemRation');
  const confirmAddItemBtn = document.getElementById('confirmAddItemBtn');
  const addItemForm = document.getElementById('addItemForm');
  const finalizeBtn = document.getElementById('finalizeBtn');
  const finalizeModalEl = document.getElementById('finalizeModal');
  const confirmFinalizeBtn = document.getElementById('confirmFinalizeBtn');
  const deductChk = document.getElementById('deductChk');
  let addedItemRations = {};
  let lastRows = [];
  let lastOverrides = {};
  const familiesInput = document.getElementById('familiesInput');

  async function doCompute(){
    const fam = parseInt(familiesInput.value||'0',10);
    if (!fam || fam < 1){ alert('Enter families count'); return; }
    const overrides = {};
    document.querySelectorAll('.ration-override').forEach(inp=>{
      const k = inp.getAttribute('data-key');
      const v = parseFloat(inp.value||'0');
      overrides[k] = v;
    });
    lastOverrides = overrides;
    planTableBody.innerHTML = '<tr><td colspan="11" class="text-muted">Computing...</td></tr>';
    try {
      const formData = new FormData();
      formData.append('families', fam);
      formData.append('overrides', JSON.stringify(overrides));
      if (Object.keys(addedItemRations).length){ formData.append('item_rations', JSON.stringify(addedItemRations)); }
      const r = await fetch('api/compute_distribution.php', { method:'POST', body: formData });
      const data = await r.json();
      if (!data.ok){ throw new Error(data.error||'Failed'); }
      renderResults(data);
    } catch(e){
      planTableBody.innerHTML = '<tr><td colspan="11" class="text-danger">Error: '+e.message+'</td></tr>';
    }
  }

  function renderResults(data){
    planTableBody.innerHTML = '';
    if (!data.rows.length){ planTableBody.innerHTML = '<tr><td colspan="11" class="text-muted">No ration-aligned items found.</td></tr>'; }
    data.rows.forEach(r=>{
      const tr = document.createElement('tr');
      tr.innerHTML = '<td>'+esc(r.item_name)+'</td>'+
        '<td>'+esc(r.inv_category||'')+'</td>'+
        '<td>'+esc(r.inv_subcategory||'')+'</td>'+
        '<td>'+num(r.ration_per_family)+'</td>'+
        '<td>'+num(r.needed_units)+'</td>'+
        '<td>'+num(r.available_units)+'</td>'+
        '<td>'+num(r.allocated_units)+'</td>'+
        '<td class="'+(r.shortfall_units>0?'text-danger fw-semibold':'')+'">'+num(r.shortfall_units)+'</td>'+
        '<td>'+num(r.remaining_units)+'</td>'+
        '<td>₱'+num(r.price_per_unit)+'</td>'+
        '<td>₱'+num(r.allocated_cost)+'</td>';
      planTableBody.appendChild(tr);
    });
    summaryEl.innerHTML = '<strong>Families:</strong> '+data.families+' | '+
      '<strong>Total Allocated Cost:</strong> ₱'+num(data.total_cost)+' | '+
      '<strong>Coverage:</strong> '+num(data.coverage_pct)+'%';
    renderPacks(data.pack_suggestions||[]);
    lastRows = data.rows || [];
    resultsSection.style.display='block';
  }

  function renderPacks(packs){
    packsTableBody.innerHTML='';
    if (!packs.length){ packsSection.style.display='none'; return; }
    packs.forEach(p=>{
      const tr=document.createElement('tr');
      tr.innerHTML='<td>'+esc(p.pack_name)+'</td>'+
        '<td>'+esc(p.pack_type)+'</td>'+
        '<td>'+num(p.families_per_pack)+'</td>'+
        '<td>'+p.packs_needed+'</td>'+
        '<td>'+p.packs_allocable+'</td>'+
        '<td>'+p.families_covered+'</td>'+
        '<td>'+num(p.coverage_pct)+'%</td>';
      packsTableBody.appendChild(tr);
    });
    packsSection.style.display='block';
  }

  function esc(s){ return (s||'').replace(/[&<>"']/g,c=>({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;' }[c])); }
  function num(n){ return (typeof n==='number'? n.toFixed(2): parseFloat(n||0).toFixed(2)); }

  computeBtn.addEventListener('click', doCompute);
  recomputeBtn.addEventListener('click', doCompute);

  // Inventory item addition
  addItemBtn.addEventListener('click', ()=>{
    loadAvailableGoods();
    selectedItemDisplay.value=''; selectedItemId.value=''; selectedItemRation.value=''; confirmAddItemBtn.disabled=true;
    const m = new bootstrap.Modal(addItemModalEl); m.show();
  });

  async function loadAvailableGoods(){
    const exclude = lastRows.map(r=>r.relief_good_id).join(',');
    invTableBody.innerHTML='<tr><td colspan="8" class="text-muted">Loading...</td></tr>';
    try {
      const r = await fetch('api/list_available_goods.php?exclude='+encodeURIComponent(exclude));
      const data = await r.json();
      if(!data.ok) throw new Error('Load failed');
      renderAvailableGoods(data.items||[]);
    } catch(e){ invTableBody.innerHTML='<tr><td colspan="8" class="text-danger">Error: '+e.message+'</td></tr>'; }
  }

  function renderAvailableGoods(items){
    invTableBody.innerHTML='';
    const term = (invSearch.value||'').toLowerCase();
    const filtered = items.filter(it=>{
      if (term){
        const hay = [it.item_name,it.inv_category,it.inv_subcategory,it.unit_size].filter(Boolean).join(' ').toLowerCase();
        return hay.includes(term);
      }
      return true;
    });
    if(!filtered.length){ invTableBody.innerHTML='<tr><td colspan="8" class="text-muted">No matching items.</td></tr>'; return; }
    filtered.forEach(it=>{
      const tr=document.createElement('tr');
      tr.innerHTML='<td>'+esc(it.item_name)+'</td>'+
        '<td>'+esc(it.inv_category||'')+'</td>'+
        '<td>'+esc(it.inv_subcategory||'')+'</td>'+
        '<td>'+it.quantity+'</td>'+
        '<td>'+esc(it.unit||'')+'</td>'+
        '<td>'+esc(it.unit_size||'')+'</td>'+
        '<td>₱'+num(it.price_per_unit||0)+'</td>'+
        '<td><button type="button" class="btn btn-sm btn-outline-success select-inv" data-id="'+it.id+'" data-name="'+esc(it.item_name)+'"><i class="fas fa-plus"></i></button></td>';
      invTableBody.appendChild(tr);
    });
    invTableBody.querySelectorAll('.select-inv').forEach(btn=>{
      btn.addEventListener('click',()=>{
        selectedItemDisplay.value = btn.getAttribute('data-name');
        selectedItemId.value = btn.getAttribute('data-id');
        selectedItemRation.value='';
        confirmAddItemBtn.disabled=false;
        selectedItemRation.focus();
      });
    });
  }
  invSearch.addEventListener('input',()=>{ // re-filter using currently loaded rows in table
    const currentItems=[];
    invTableBody.querySelectorAll('tr').forEach(tr=>{
      const btn=tr.querySelector('.select-inv');
      if(btn){
        currentItems.push({
          id: parseInt(btn.getAttribute('data-id'),10),
          item_name: tr.children[0].textContent,
          inv_category: tr.children[1].textContent,
          inv_subcategory: tr.children[2].textContent,
          quantity: tr.children[3].textContent,
          unit: tr.children[4].textContent,
          unit_size: tr.children[5].textContent,
          price_per_unit: parseFloat((tr.children[6].textContent||'').replace(/[^0-9.]/g,''))
        });
      }
    });
    renderAvailableGoods(currentItems);
  });

  addItemForm.addEventListener('submit',(e)=>{
    e.preventDefault();
    const id = parseInt(selectedItemId.value||'0',10);
    const ration = parseFloat(selectedItemRation.value||'0');
    if(!id || ration<0){ alert('Select item and valid ration'); return; }
    addedItemRations[id]=ration; // store
    // Recompute including added items
    recomputeWithExtras();
    const inst = bootstrap.Modal.getInstance(addItemModalEl); if(inst) inst.hide();
  });

  function recomputeWithExtras(){
    const fam = parseInt(familiesInput.value||'0',10);
    if(!fam){ alert('Enter families count'); return; }
    const overrides = {};
    document.querySelectorAll('.ration-override').forEach(inp=>{
      overrides[inp.getAttribute('data-key')] = parseFloat(inp.value||'0');
    });
    lastOverrides = overrides;
    planTableBody.innerHTML = '<tr><td colspan="11" class="text-muted">Computing...</td></tr>';
    const fd = new FormData();
    fd.append('families', fam);
    fd.append('overrides', JSON.stringify(overrides));
    fd.append('item_rations', JSON.stringify(addedItemRations));
    fetch('api/compute_distribution.php', {method:'POST', body:fd})
      .then(r=>r.json())
      .then(data=>{ if(!data.ok) throw new Error(data.error||'Failed'); renderResults(data); })
      .catch(e=>{ planTableBody.innerHTML='<tr><td colspan="11" class="text-danger">Error: '+e.message+'</td></tr>'; });
  }

  // Finalize & deduct
  finalizeBtn.addEventListener('click', ()=>{
    if (!lastRows.length) { alert('Compute the plan first.'); return; }
    const m = new bootstrap.Modal(finalizeModalEl); m.show();
  });
  confirmFinalizeBtn.addEventListener('click', async ()=>{
    const fam = parseInt(familiesInput.value||'0',10);
    if(!fam){ alert('Families required'); return; }
    try{
      confirmFinalizeBtn.disabled = true;
      const fd = new FormData();
      fd.append('families', fam);
      fd.append('rows', JSON.stringify(lastRows));
      fd.append('overrides', JSON.stringify(lastOverrides||{}));
      fd.append('deduct', deductChk.checked ? '1' : '0');
      const r = await fetch('api/finalize_distribution.php', {method:'POST', body: fd});
      const data = await r.json();
      if (!data.ok) throw new Error(data.error||'Failed to finalize');
      const inst = bootstrap.Modal.getInstance(finalizeModalEl); if(inst) inst.hide();
      alert('Distribution finalized. Event ID: '+data.event_id);
    }catch(e){ alert('Error: '+e.message); }
    finally{ confirmFinalizeBtn.disabled=false; }
  });

})();
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
