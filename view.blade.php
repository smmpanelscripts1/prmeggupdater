@php
  $lib = '/blueprint_extensions/prmeggupdater/lib';
  if (!is_dir($lib)) {
      $lib = dirname(__DIR__) . '/lib';
      // When rendered from installed path, __DIR__ is the extension root for view
      if (!is_dir($lib)) {
          $lib = base_path('.blueprint/extensions/prmeggupdater/lib');
      }
  }
  require_once $lib . '/Settings.php';
  require_once $lib . '/Registry.php';
  require_once $lib . '/JobLog.php';

  $settings = \PrmEggUpdater\Settings::get();
  $profiles = \PrmEggUpdater\Registry::all();
  $latest = \PrmEggUpdater\JobLog::latest();
  $profilesJson = array_values(array_map(static function ($p) {
      return [
          'id' => $p['id'],
          'name' => $p['name'] ?? $p['id'],
          'description' => $p['description'] ?? '',
          'enabled' => (bool) ($p['enabled'] ?? false),
      ];
  }, $profiles));
@endphp

<link rel="stylesheet" href="/assets/extensions/prmeggupdater/admin.style.css?v=0.1.2">

<div class="prm-eu">
  <div style="margin-bottom:14px">
    <h2 style="margin:0 0 4px;font-size:20px;font-weight:700">PRM Egg Updater</h2>
    <p class="eu-muted" style="margin:0">Egg profillerine göre volume sync + rolling restart. Şu an ana profil: <strong>nginx-egg</strong>. CS2 vb. yarın aynı registry’ye eklenir.</p>
  </div>

  @if(session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
  @endif

  <div class="eu-grid">
    <div class="eu-card">
      <h3>Profil</h3>
      <label>Egg profili</label>
      <select id="eu-profile">
        @foreach($profiles as $p)
          <option value="{{ $p['id'] }}" @if(!empty($p['enabled'])) selected @endif>
            {{ $p['name'] ?? $p['id'] }} {{ !empty($p['enabled']) ? '' : '(disabled)' }}
          </option>
        @endforeach
      </select>
      <p id="eu-profile-desc" class="eu-muted" style="margin-top:8px"></p>

      <div class="eu-actions">
        <button type="button" class="btn btn-default" id="eu-preview">Önizle (eşleşen sunucular)</button>
        <button type="button" class="btn btn-warning" id="eu-dry">Dry-run</button>
        <button type="button" class="btn btn-primary" id="eu-run">Uygula + Restart</button>
      </div>

      <div style="margin-top:14px">
        <h3>Eşleşen sunucular</h3>
        <div id="eu-targets" class="eu-muted">Henüz önizleme yok.</div>
      </div>
    </div>

    <div class="eu-card">
      <h3>Ayarlar</h3>
      <form method="post" action="/extensions/prmeggupdater/settings">
        @csrf
        <label>Volume root</label>
        <input type="text" name="volume_root" value="{{ $settings['volume_root'] }}">
        <label>Work dir (git clone)</label>
        <input type="text" name="work_dir" value="{{ $settings['work_dir'] }}">
        <label>Nginx egg id</label>
        <input type="number" name="egg_id_nginx" value="{{ (int) $settings['egg_id_nginx'] }}">
        <label style="margin-top:10px">
          <input type="checkbox" name="allow_run" value="1" @if(!empty($settings['allow_run'])) checked @endif>
          Gerçek run’a izin ver
        </label>
        <div class="eu-actions">
          <button type="submit" class="btn btn-default">Kaydet</button>
        </div>
      </form>
      <p class="eu-muted" style="margin-top:10px">Panel ile Wings volume’ları aynı makinede olmalı (local docker / tek node). Multi-node için sonra node agent eklenir.</p>
    </div>
  </div>

  <div class="eu-card" style="margin-top:16px">
    <h3>Job log @if($latest)<span class="eu-pill">{{ $latest['id'] ?? '' }} · {{ $latest['status'] ?? '' }}</span>@endif</h3>
    <div id="eu-log" class="eu-log">{{ $latest ? implode("\n", $latest['lines'] ?? []) : 'Log boş.' }}</div>
  </div>
</div>

<script>
(function () {
  var profiles = @json($profilesJson);

  var sel = document.getElementById('eu-profile');
  var desc = document.getElementById('eu-profile-desc');
  var targets = document.getElementById('eu-targets');
  var logEl = document.getElementById('eu-log');
  var pollTimer = null;

  function csrf() {
    var m = document.querySelector('meta[name="csrf-token"]');
    if (m) return m.getAttribute('content');
    var i = document.querySelector('input[name="_token"]');
    return i ? i.value : '';
  }

  function currentProfile() {
    var id = sel.value;
    for (var i = 0; i < profiles.length; i++) if (profiles[i].id === id) return profiles[i];
    return null;
  }

  function refreshDesc() {
    var p = currentProfile();
    if (!p) { desc.textContent = ''; return; }
    desc.innerHTML = (p.enabled ? '<span class="eu-pill on">enabled</span> ' : '<span class="eu-pill off">disabled</span> ') + (p.description || '');
  }

  function renderTargets(data) {
    if (!data || !data.targets) {
      targets.textContent = 'Hedef yok.';
      return;
    }
    var html = '<p class="eu-muted">Eşleşen: <strong>' + data.matched + '</strong> · volume_root=' + data.volume_root + '</p>';
    html += '<div style="max-height:280px;overflow:auto"><table><thead><tr><th>Name</th><th>UUID</th><th>Egg</th><th>Run</th></tr></thead><tbody>';
    data.targets.forEach(function (t) {
      html += '<tr><td>' + (t.name || '') + '</td><td style="font-family:monospace">' + t.uuid + '</td><td>' + t.egg_id + '</td><td>' + (t.running ? 'yes' : 'no') + '</td></tr>';
    });
    html += '</tbody></table></div>';
    targets.innerHTML = html;
  }

  function setLog(text) { logEl.textContent = text || ''; logEl.scrollTop = logEl.scrollHeight; }

  function pollJob(id) {
    if (pollTimer) clearInterval(pollTimer);
    pollTimer = setInterval(function () {
      fetch('/extensions/prmeggupdater/api/job/' + encodeURIComponent(id), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (job) {
          if (!job || job.error) return;
          setLog((job.lines || []).join('\n'));
          if (job.status && job.status !== 'running') {
            clearInterval(pollTimer);
            pollTimer = null;
          }
        })
        .catch(function () {});
    }, 1200);
  }

  function run(dry) {
    var id = sel.value;
    setLog((dry ? 'Dry-run' : 'Run') + ' başlıyor…');
    fetch('/extensions/prmeggupdater/api/run/' + encodeURIComponent(id), {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-TOKEN': csrf(),
        'Accept': 'application/json'
      },
      body: JSON.stringify({ dry_run: !!dry })
    })
      .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
      .then(function (x) {
        if (!x.ok) { setLog((x.j && x.j.error) || 'Run failed'); return; }
        setLog('job=' + x.j.job_id + '\n');
        pollJob(x.j.job_id);
      })
      .catch(function (e) { setLog(String(e)); });
  }

  document.getElementById('eu-preview').addEventListener('click', function () {
    var id = sel.value;
    targets.textContent = 'Yükleniyor…';
    fetch('/extensions/prmeggupdater/api/preview/' + encodeURIComponent(id), { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (data) {
        if (data.error) { targets.textContent = data.error; return; }
        renderTargets(data);
      })
      .catch(function (e) { targets.textContent = String(e); });
  });

  document.getElementById('eu-dry').addEventListener('click', function () { run(true); });
  document.getElementById('eu-run').addEventListener('click', function () {
    if (!confirm('Seçili profil tüm eşleşen sitelere uygulanacak ve container restart edilecek. Devam?')) return;
    run(false);
  });

  sel.addEventListener('change', refreshDesc);
  refreshDesc();
})();
</script>
