<?php
require_once __DIR__ . '/includes/session.php';
liga_require_login();
require_once __DIR__ . '/../dbconnect.php';
require_once __DIR__ . '/includes/puroks.php';
$barangay = get_liga_barangay_name();
ensure_purok_schema($conn);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Purok Monitor - <?php echo htmlspecialchars($barangay ?: 'Barangay'); ?></title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="/assets/css/app.css" rel="stylesheet">
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
<link rel="stylesheet" href="https://unpkg.com/leaflet-draw@1.0.4/dist/leaflet.draw.css" />
<style>
  #map { width:100%; height:440px; }
  .purok-color-box { width:18px; height:18px; border-radius:3px; border:1px solid #333; display:inline-block; margin-right:6px; }
  .leaflet-container { background:#f8fafc; }
  .step-box { background:#ffffff; border:1px solid #e1e5ec; border-radius:8px; padding:12px; font-size:.85rem; }
  .step-box ol { padding-left:18px; margin:0; }
  .quick-colors button { width:24px; height:24px; border:none; border-radius:50%; cursor:pointer; }
  .quick-colors button.active { outline:2px solid #222; }
  .floating-tools { position:absolute; top:10px; left:10px; z-index:1000; display:flex; flex-direction:column; gap:8px; max-width: 260px; }
  .floating-tools .btn { font-size:.75rem; padding:4px 8px; }
  .tools-block { background:#ffffff; border:1px solid #e1e5ec; border-radius:8px; padding:8px; box-shadow:0 1px 2px rgba(0,0,0,.04); }
  .tools-title { font-size:.75rem; font-weight:600; color:#334155; margin-bottom:6px; text-transform:uppercase; letter-spacing:.02em; display:flex; align-items:center; gap:6px; }
  .tools-title .dot { width:8px; height:8px; border-radius:50%; display:inline-block; }
  .tools-sep { height:1px; background:#e2e8f0; margin:4px 0; }
  @media (max-width: 768px){ #map{ height:360px; } }
</style>
</head>
<body class="bg-light">
<div class="container-fluid py-3">
  <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <h1 class="h4 m-0 text-primary-custom"><i class="fas fa-map-marker-alt me-2"></i>Purok Monitor</h1>
    <div>
      <a href="dashboard.php" class="btn btn-sm btn-outline-secondary"><i class="fas fa-arrow-left me-1"></i>Back</a>
    </div>
  </div>
  <div class="alert alert-info small mb-3">
    Track and color-code your barangay's puroks. Draw areas on the map, assign household counts, and update totals. This data is barangay-managed only.
  </div>
  <div class="row g-3">
    <div class="col-12">
      <div class="card mb-3">
        <div class="card-header d-flex justify-content-between align-items-center"><strong>Map</strong><span class="small text-muted">Barangay: <?php echo htmlspecialchars($barangay ?: 'N/A'); ?></span></div>
        <div class="card-body p-0">
          <div id="map"></div>
        </div>
      </div>
    </div>
    <div class="col-12">
      <div class="card mb-3">
        <div class="card-header"><strong>Add / Update Purok</strong></div>
        <div class="card-body">
          <form id="purokForm" class="row g-2">
            <div class="col-12">
              <label class="form-label">Purok Name *</label>
              <input type="text" class="form-control" name="purok_name" id="purokName" required maxlength="150">
            </div>
            <div class="col-6">
              <label class="form-label">Households *</label>
              <input type="number" min="0" class="form-control" name="households_count" id="householdsCount" required>
            </div>
            <div class="col-6">
              <label class="form-label">Color</label>
              <input type="color" class="form-control form-control-color" name="color_hex" id="colorHex" value="#1e90ff" title="Pick color">
            </div>
            <div class="col-12">
              <label class="form-label">Shape (auto-filled)</label>
              <textarea class="form-control" id="geojsonField" name="geojson" rows="3" readonly placeholder="Draw a polygon or rectangle on map to capture GeoJSON"></textarea>
            </div>
            <div class="col-12 d-flex gap-2">
              <button type="submit" class="btn btn-primary"><i class="fas fa-save me-1"></i>Save Purok</button>
              <button type="button" id="resetShapeBtn" class="btn btn-outline-secondary"><i class="fas fa-times me-1"></i>Clear Shape</button>
            </div>
          </form>
        </div>
      </div>
      <div class="card mb-3">
        <div class="card-header d-flex justify-content-between align-items-center">
          <strong>Puroks</strong>
          <span class="badge bg-primary" id="barangayTotal">Total Households: 0</span>
        </div>
        <div class="card-body p-0">
          <div class="row g-3">
            <table class="table table-sm table-hover mb-0" id="puroksTable">
              <thead class="table-light"><tr><th>Purok</th><th>Households</th><th>Color</th><th></th></tr></thead>
              <tbody></tbody>
            </table>
          </div>
        </div>
      </div>
              <div class="step-box mb-3">
                <strong>How to Mark Puroks</strong>
                <ol class="mt-2 mb-0">
                  <li>Click <em>Draw Purok</em>, then outline the area (polygon or rectangle).</li>
                  <li>Fill in households and choose a color. Shape auto-fills.</li>
                  <li>Press <em>Save Purok</em>. It appears in the list & map.</li>
                  <li>Use <em>Zoom to Puroks</em> to view all shapes, or <em>Recenter Barangay</em> to refocus.</li>
                </ol>
                <div class="mt-2 small text-muted">Keep shapes simple. You can redraw by clearing shape before saving.</div>
              </div>
    </div>
  </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://kit.fontawesome.com/a2d9d6e73d.js" crossorigin="anonymous"></script>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="https://unpkg.com/leaflet-draw@1.0.4/dist/leaflet.draw.js"></script>
<script>
(function(){
  // Approximate center coordinates per known barangay (can be refined later or replaced by real geojson)
  const barangayCenters = {
    'Linao': { center:[11.0039,124.6068], zoom:14 },
    'Alta Vista': { center:[11.0072,124.5985], zoom:14 },
    'Bagong Buhay': { center:[11.0015,124.6152], zoom:14 },
    'Bantigue': { center:[11.0122,124.6131], zoom:14 }
  };
  const currentBarangay = <?php echo json_encode($barangay); ?>;
  const fallbackView = [11.0,124.6];
  const viewCfg = barangayCenters[currentBarangay] || { center:fallbackView, zoom:12 };
  const map = L.map('map').setView(viewCfg.center, viewCfg.zoom);
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; OpenStreetMap contributors'
  }).addTo(map);

  const drawnItems = new L.FeatureGroup();
  map.addLayer(drawnItems);
  const drawOptions = { circle:false, marker:false, polyline:false, circlemarker:false };
  const drawControl = new L.Control.Draw({ draw: drawOptions, edit: { featureGroup: drawnItems } });
  map.addControl(drawControl);

  // Floating tool buttons for simplified actions
  const toolsDiv = document.createElement('div'); toolsDiv.className='floating-tools';
  toolsDiv.innerHTML = `
    <div class="tools-block">
      <div class="tools-title"><span class="dot" style="background:#2563eb"></span> Purok Tools</div>
      <div class="d-flex flex-wrap gap-2">
        <button id="drawPurokBtn" class="btn btn-primary btn-sm"><i class="fa fa-draw-polygon me-1"></i>Draw Purok</button>
        <button id="cancelDrawBtn" class="btn btn-warning btn-sm d-none"><i class="fa fa-ban me-1"></i>Cancel Drawing</button>
        <button id="zoomAllBtn" class="btn btn-outline-secondary btn-sm"><i class="fa fa-expand me-1"></i>Zoom to Puroks</button>
      </div>
    </div>
    <div class="tools-block">
      <div class="tools-title"><span class="dot" style="background:#db2777"></span> Boundary Tools</div>
      <div class="d-flex flex-wrap gap-2">
        <button id="drawBoundaryBtn" class="btn btn-outline-primary btn-sm"><i class="fa fa-vector-square me-1"></i>Draw Boundary</button>
        <button id="saveBoundaryBtn" class="btn btn-success btn-sm d-none"><i class="fa fa-save me-1"></i>Save Boundary</button>
        <button id="recenterBtn" class="btn btn-outline-secondary btn-sm"><i class="fa fa-location-crosshairs me-1"></i>Recenter Barangay</button>
      </div>
    </div>
  `;
  document.querySelector('#map').appendChild(toolsDiv);

  const geojsonField = document.getElementById('geojsonField');
  const purokForm = document.getElementById('purokForm');
  const puroksTableBody = document.querySelector('#puroksTable tbody');
  const barangayTotalEl = document.getElementById('barangayTotal');
  const resetShapeBtn = document.getElementById('resetShapeBtn');

  let purokLayers = {}; // id => layer reference
  let boundaryLayer = null; let boundaryGeo = null;
  let activeDraw = null; let activeMode = null; // 'purok' | 'boundary' | null

  function startPurokDraw(){
    if(activeDraw){ try{ activeDraw.disable(); }catch(e){} }
    const polygonDrawer = new L.Draw.Polygon(map, drawControl.options.draw.polygon || {});
    activeDraw = polygonDrawer; activeMode = 'purok';
    polygonDrawer.enable();
  }
  function startBoundaryDraw(){
    if(activeDraw){ try{ activeDraw.disable(); }catch(e){} }
    const polygonDrawer = new L.Draw.Polygon(map, drawControl.options.draw.polygon || {});
    activeDraw = polygonDrawer; activeMode = 'boundary';
    polygonDrawer.enable();
  }

  const cancelBtn = document.getElementById('cancelDrawBtn');
  function showCancel(){ cancelBtn.classList.remove('d-none'); }
  function hideCancel(){ cancelBtn.classList.add('d-none'); }

  document.getElementById('drawPurokBtn').addEventListener('click', startPurokDraw);
  document.getElementById('recenterBtn').addEventListener('click', ()=>{
    if(boundaryLayer){ map.fitBounds(boundaryLayer.getBounds().pad(0.1)); } else { map.setView(viewCfg.center, viewCfg.zoom); }
  });
  document.getElementById('zoomAllBtn').addEventListener('click', ()=>{
    const layers = Object.values(purokLayers);
    if(boundaryLayer){ layers.push(boundaryLayer); }
    if(!layers.length){ if(boundaryLayer){ map.fitBounds(boundaryLayer.getBounds().pad(0.1)); } else { map.setView(viewCfg.center, viewCfg.zoom); } return; }
    const group = L.featureGroup(layers); map.fitBounds(group.getBounds().pad(0.15));
  });
  document.getElementById('drawBoundaryBtn').addEventListener('click', startBoundaryDraw);
  cancelBtn.addEventListener('click', ()=>{
    if(activeDraw && typeof activeDraw.disable === 'function') { activeDraw.disable(); }
    activeDraw = null; activeMode = null; hideCancel();
  });

  // ESC key cancels active drawing
  document.addEventListener('keydown', (e)=>{
    if (e.key === 'Escape' || e.key === 'Esc') {
      if(activeDraw && typeof activeDraw.disable === 'function') { activeDraw.disable(); }
      activeDraw = null; activeMode = null; hideCancel();
    }
  });

  function loadPuroks(){
    puroksTableBody.innerHTML = '<tr><td colspan="4" class="text-muted">Loading...</td></tr>';
    fetch('api/puroks_list.php')
      .then(r=>r.json())
      .then(data=>{
        if(!data.ok) throw new Error(data.error||'Load failed');
        renderPuroks(data);
      })
      .catch(e=>{ puroksTableBody.innerHTML='<tr><td colspan="4" class="text-danger">'+e.message+'</td></tr>'; });
  }

  function renderPuroks(data){
    puroksTableBody.innerHTML='';
    barangayTotalEl.textContent = 'Total Households: '+(data.total_households||0);
    // Clear existing layers
    Object.values(purokLayers).forEach(l=>{ map.removeLayer(l); });
    purokLayers = {};
    if(!data.puroks.length){ puroksTableBody.innerHTML='<tr><td colspan="4" class="text-muted">No puroks yet.</td></tr>'; return; }
    data.puroks.forEach(p=>{
      const tr=document.createElement('tr');
      tr.innerHTML='<td>'+escapeHtml(p.purok_name)+'</td>'+
        '<td>'+p.households_count+'</td>'+
        '<td><span class="purok-color-box" style="background:'+(p.color_hex||'#ccc')+'"></span></td>'+
        '<td class="text-end"><button class="btn btn-sm btn-outline-primary me-1 edit-purok" data-id="'+p.id+'">Edit</button><button class="btn btn-sm btn-outline-danger delete-purok" data-id="'+p.id+'">Del</button></td>';
      puroksTableBody.appendChild(tr);
      if (p.geojson){
        try {
          const gj = JSON.parse(p.geojson);
          const layer = L.geoJSON(gj, { style: { color: p.color_hex||'#1e90ff', weight:2, fillOpacity:0.3 } }).addTo(map);
          layer.bindPopup('<strong>'+escapeHtml(p.purok_name)+'</strong><br>Households: '+p.households_count);
          purokLayers[p.id]=layer;
        } catch(e){ /* ignore invalid geojson */ }
      }
    });
    attachRowHandlers(data.puroks);
  }

  function attachRowHandlers(rows){
    puroksTableBody.querySelectorAll('.edit-purok').forEach(btn=>{
      btn.addEventListener('click',()=>{
        const id = parseInt(btn.getAttribute('data-id'),10);
        const row = rows.find(r=>r.id==id); if(!row) return;
        document.getElementById('purokName').value = row.purok_name;
        document.getElementById('householdsCount').value = row.households_count;
        document.getElementById('colorHex').value = row.color_hex || '#1e90ff';
        document.getElementById('geojsonField').value = row.geojson || '';
        // Highlight layer if exists
        if (purokLayers[id]) { map.fitBounds(purokLayers[id].getBounds()); }
      });
    });
    puroksTableBody.querySelectorAll('.delete-purok').forEach(btn=>{
      btn.addEventListener('click',()=>{
        const id = parseInt(btn.getAttribute('data-id'),10);
        if(!confirm('Delete this purok?')) return;
        const fd = new FormData(); fd.append('id', id);
        fetch('api/purok_delete.php',{method:'POST', body:fd})
          .then(r=>r.json()).then(data=>{ if(!data.ok) throw new Error(data.error||'Delete failed'); renderPuroks(data); })
          .catch(e=>alert('Error: '+e.message));
      });
    });
  }

  map.on(L.Draw.Event.DRAWSTART, function(){ showCancel(); });
  map.on(L.Draw.Event.DRAWSTOP, function(){ hideCancel(); activeDraw=null; activeMode=null; });
  map.on(L.Draw.Event.CREATED, function (e) {
    hideCancel(); activeDraw=null;
    const layer = e.layer;
    if(activeMode === 'boundary'){
      boundaryGeo = layer.toGeoJSON();
      if(boundaryLayer){ map.removeLayer(boundaryLayer); }
      boundaryLayer = L.geoJSON(boundaryGeo, {style:{color:'#ff1493',weight:2,fillOpacity:0.05,dashArray:'4,3'}}).addTo(map).bindPopup('<strong>Barangay Boundary</strong>');
      document.getElementById('saveBoundaryBtn').classList.remove('d-none');
      map.fitBounds(boundaryLayer.getBounds().pad(0.1));
      activeMode=null; return;
    }
    // Default to purok shape capture
    drawnItems.clearLayers();
    drawnItems.addLayer(layer);
    const gj = layer.toGeoJSON();
    geojsonField.value = JSON.stringify(gj);
    if(!purokName.value){ const suggested = 'Purok ' + (Object.keys(purokLayers).length + 1); purokName.value = suggested; }
    householdsCount.focus();
    activeMode=null;
  });
    document.getElementById('saveBoundaryBtn').addEventListener('click', ()=>{
      if(!boundaryGeo){ alert('Draw a boundary first.'); return; }
      const fd = new FormData(); fd.append('geojson', JSON.stringify(boundaryGeo));
      fetch('api/barangay_boundary_save.php',{method:'POST',body:fd})
        .then(r=>r.json()).then(d=>{ if(!d.ok) throw new Error(d.error||'Save failed'); alert('Boundary '+d.mode+'.'); document.getElementById('saveBoundaryBtn').classList.add('d-none'); })
        .catch(e=>alert('Error: '+e.message));
    });

    function loadBoundary(){
      fetch('api/barangay_boundary_get.php')
        .then(r=>r.json()).then(d=>{
          if(!d.ok || !d.geojson) return; try {
            const gj = JSON.parse(d.geojson); boundaryGeo = gj;
            boundaryLayer = L.geoJSON(gj, {style:{color:'#ff1493',weight:2,fillOpacity:0.05,dashArray:'4,3'}}).addTo(map).bindPopup('<strong>'+escapeHtml(d.barangay)+' Boundary</strong>');
            map.fitBounds(boundaryLayer.getBounds().pad(0.1));
          } catch(e){ /* ignore */ }
        });
    }
  resetShapeBtn.addEventListener('click',()=>{ drawnItems.clearLayers(); geojsonField.value=''; purokName.value=''; });

  // Quick color palette
  document.querySelectorAll('.quick-colors button').forEach(btn=>{
    btn.addEventListener('click',()=>{
      document.querySelectorAll('.quick-colors button').forEach(b=>b.classList.remove('active'));
      btn.classList.add('active');
      colorHex.value = btn.getAttribute('data-color');
    });
  });

  purokForm.addEventListener('submit', e=>{
    e.preventDefault();
    const fd = new FormData(purokForm);
    fetch('api/purok_save.php',{method:'POST', body:fd})
      .then(r=>r.json())
      .then(data=>{ if(!data.ok) throw new Error(data.error||'Save failed'); purokForm.reset(); geojsonField.value=''; drawnItems.clearLayers(); renderPuroks(data); })
      .catch(e=>alert('Error: '+e.message));
  });

  function escapeHtml(s){ return (s||'').replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;","'":"&#39;"}[c])); }
  loadPuroks(); loadBoundary();
  // Auto-fit existing puroks if any after load (delay to allow render)
  setTimeout(()=>{ const layers = Object.values(purokLayers); if(layers.length){ const fg=L.featureGroup(layers); map.fitBounds(fg.getBounds().pad(0.15)); } }, 800);
})();
</script>
</body>
</html>