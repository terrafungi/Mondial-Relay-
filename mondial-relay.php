<?php
/* =====================================================================
   Outil d'expédition Mondial Relay — API Web Service (WSI2)
   - Expéditeur libre + expéditeurs enregistrés
   - Livraison en Point Relais (widget carte) ou à domicile
   - Étiquette PDF (A4 / A5 / 10x15) + numéro de suivi + historique
   Prérequis : PHP 7.4+ avec l'extension SOAP activée.
   ===================================================================== */

// ---------- CONFIGURATION (à remplir avec tes identifiants Mondial Relay) ----------
const MR_ENSEIGNE    = 'BDTEST13';   // Code enseigne (8 caractères). BDTEST13 = compte de test
const MR_CLE_PRIVEE  = 'PrivateK';   // Clé privée fournie par Mondial Relay
const MR_MARQUE      = 'BDTEST  ';   // Code marque pour le widget Point Relais (8 car., espaces compris)
const APP_PASSWORD   = 'change-moi'; // Mot de passe d'accès à l'outil
const MR_WSDL        = 'https://api.mondialrelay.com/Web_Services.asmx?WSDL';
const DATA_DIR       = __DIR__ . '/mr-data';
// -----------------------------------------------------------------------------------

session_start();
if (!is_dir(DATA_DIR)) { @mkdir(DATA_DIR, 0700, true); @file_put_contents(DATA_DIR.'/.htaccess', "Require all denied\nDeny from all\n"); }

function jload($f) { $p = DATA_DIR."/$f"; return is_file($p) ? (json_decode(file_get_contents($p), true) ?: []) : []; }
function jsave($f, $d) { file_put_contents(DATA_DIR."/$f", json_encode($d, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)); }
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// Mondial Relay n'accepte que des majuscules sans accents et quelques caractères
function mr_txt($s, $max = 32, $pattern = "/[^0-9A-Z_\-'., \/]/") {
    $s = trim((string)$s);
    $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    if ($t !== false) $s = $t;
    $s = strtoupper($s);
    $s = preg_replace($pattern, ' ', $s);
    $s = preg_replace('/\s+/', ' ', $s);
    return substr(trim($s), 0, $max);
}
function mr_ville($s) { return mr_txt($s, 26, "/[^A-Z_\-' ]/"); }
function mr_cp($s)    { return substr(preg_replace('/[^0-9A-Z]/', '', strtoupper((string)$s)), 0, 10); }
function mr_pays($s)  { return substr(preg_replace('/[^A-Z]/', '', strtoupper((string)$s)), 0, 2); }
function mr_tel($s)   {
    $s = preg_replace('/[^0-9+]/', '', (string)$s);
    if (preg_match('/^0[1-9]\d{8}$/', $s)) $s = '+33' . substr($s, 1); // 06... -> +336...
    return substr($s, 0, 20);
}
function mr_mail($s)  { $s = strtolower(trim((string)$s)); return filter_var($s, FILTER_VALIDATE_EMAIL) ? substr($s, 0, 70) : ''; }

const MR_STATS = [
  0=>'OK', 1=>'Enseigne invalide', 2=>'Numéro d\'enseigne vide ou inexistant', 8=>'Mot de passe ou hachage invalide',
  9=>'Ville non reconnue ou non unique', 10=>'Type de collecte invalide', 11=>'Point Relais de collecte invalide',
  12=>'Pays du Point Relais de collecte invalide', 13=>'Type de livraison invalide', 14=>'Point Relais de livraison invalide',
  15=>'Pays du Point Relais de livraison invalide', 20=>'Poids du colis invalide', 21=>'Taille (longueur + hauteur) invalide',
  22=>'Taille du colis invalide', 24=>'Numéro d\'expédition invalide', 30=>'Adresse (ligne 1) invalide', 31=>'Adresse (ligne 2) invalide',
  33=>'Adresse (ligne 3) invalide', 34=>'Adresse (ligne 4) invalide', 35=>'Ville invalide', 36=>'Code postal invalide',
  37=>'Pays invalide', 38=>'Numéro de téléphone invalide', 39=>'Adresse e-mail invalide', 40=>'Paramètres manquants',
  42=>'Montant CRT invalide', 43=>'Devise CRT invalide', 44=>'Valeur du colis invalide', 45=>'Devise de la valeur invalide',
  46=>'Plage de numéros d\'expédition épuisée', 47=>'Nombre de colis invalide', 48=>'Multi-colis en Point Relais interdit',
  49=>'Action invalide', 60=>'Champ texte libre invalide', 61=>'Top avisage invalide', 62=>'Instruction de livraison invalide',
  63=>'Assurance invalide', 64=>'Temps de montage invalide', 65=>'Top rendez-vous invalide', 66=>'Top reprise invalide',
  74=>'Langue invalide', 78=>'Pays de collecte invalide', 79=>'Pays de livraison invalide', 95=>'Compte enseigne non activé',
  97=>'Clé de sécurité invalide', 98=>'Erreur générique (paramètres invalides)', 99=>'Erreur générique du service',
];

function mr_creer_expedition(array $f) {
    $mode = in_array($f['mode'] ?? '', ['24R','24L','HOM','LD1'], true) ? $f['mode'] : '24R';
    $relais = in_array($mode, ['24R','24L'], true);
    // L'ORDRE des paramètres compte : la clé de sécurité est le MD5 de leur concaténation + clé privée
    $p = [
      'Enseigne'=>MR_ENSEIGNE, 'ModeCol'=>'CCC', 'ModeLiv'=>$mode,
      'NDossier'=>mr_txt($f['ref'] ?? '', 15, '/[^0-9A-Z_\-]/'), 'NClient'=>'',
      'Expe_Langage'=>'FR',
      'Expe_Ad1'=>mr_txt($f['e_nom']), 'Expe_Ad2'=>mr_txt($f['e_societe'] ?? ''),
      'Expe_Ad3'=>mr_txt($f['e_rue']), 'Expe_Ad4'=>mr_txt($f['e_comp'] ?? ''),
      'Expe_Ville'=>mr_ville($f['e_ville']), 'Expe_CP'=>mr_cp($f['e_cp']), 'Expe_Pays'=>mr_pays($f['e_pays'] ?: 'FR'),
      'Expe_Tel1'=>mr_tel($f['e_tel']), 'Expe_Tel2'=>'', 'Expe_Mail'=>mr_mail($f['e_mail'] ?? ''),
      'Dest_Langage'=>'FR',
      'Dest_Ad1'=>mr_txt($f['d_nom']), 'Dest_Ad2'=>mr_txt($f['d_societe'] ?? ''),
      'Dest_Ad3'=>mr_txt($f['d_rue']), 'Dest_Ad4'=>mr_txt($f['d_comp'] ?? ''),
      'Dest_Ville'=>mr_ville($f['d_ville']), 'Dest_CP'=>mr_cp($f['d_cp']), 'Dest_Pays'=>mr_pays($f['d_pays'] ?: 'FR'),
      'Dest_Tel1'=>mr_tel($f['d_tel'] ?? ''), 'Dest_Tel2'=>'', 'Dest_Mail'=>mr_mail($f['d_mail'] ?? ''),
      'Poids'=>(string)max(15, (int)($f['poids'] ?? 0)), 'Longueur'=>'', 'Taille'=>'',
      'NbColis'=>'1', 'CRT_Valeur'=>'0', 'CRT_Devise'=>'', 'Exp_Valeur'=>'', 'Exp_Devise'=>'',
      'COL_Rel_Pays'=>'', 'COL_Rel'=>'',
      'LIV_Rel_Pays'=>$relais ? mr_pays($f['r_pays'] ?: 'FR') : '',
      'LIV_Rel'=>$relais ? preg_replace('/\D/', '', $f['r_id'] ?? '') : '',
      'TAvisage'=>'', 'TReprise'=>'', 'Montage'=>'', 'TRDV'=>'', 'Assurance'=>'', 'Instructions'=>'',
    ];
    if ($relais && $p['LIV_Rel'] === '') return ['ok'=>false, 'err'=>'Choisis un Point Relais de livraison.'];
    $p['Security'] = strtoupper(md5(implode('', $p) . MR_CLE_PRIVEE));
    $p['Texte'] = '';

    if (!class_exists('SoapClient')) return ['ok'=>false, 'err'=>'Extension PHP SOAP non activée sur le serveur.'];
    try {
        $c = new SoapClient(MR_WSDL, ['trace'=>0, 'exceptions'=>true, 'connection_timeout'=>20]);
        $r = $c->WSI2_CreationEtiquette($p)->WSI2_CreationEtiquetteResult;
    } catch (Throwable $e) {
        return ['ok'=>false, 'err'=>'Erreur de connexion à Mondial Relay : '.$e->getMessage()];
    }
    $stat = (int)$r->STAT;
    if ($stat !== 0) return ['ok'=>false, 'err'=>"Code $stat : ".(MR_STATS[$stat] ?? 'voir la documentation Mondial Relay')];
    return ['ok'=>true, 'num'=>$r->ExpeditionNum, 'url'=>'https://www.mondialrelay.com'.$r->URL_Etiquette,
            'dest_cp'=>$p['Dest_CP'], 'dest'=>$p['Dest_Ad1'], 'expe'=>$p['Expe_Ad1'], 'mode'=>$mode, 'poids'=>$p['Poids']];
}
function label_url($url, $fmt) { return preg_replace('/format=[^&]*/i', 'format='.$fmt, $url); }
function suivi_url($num, $cp)  { return 'https://www.mondialrelay.fr/suivi-de-colis/?numeroExpedition='.urlencode($num).'&codePostal='.urlencode($cp); }

// ---------- Connexion ----------
if (isset($_GET['logout'])) { session_destroy(); header('Location: ?'); exit; }
if (isset($_POST['login'])) {
    if (hash_equals(APP_PASSWORD, (string)$_POST['pwd'])) { $_SESSION['ok'] = 1; $_SESSION['csrf'] = bin2hex(random_bytes(16)); }
    header('Location: ?'); exit;
}
$logged = !empty($_SESSION['ok']);

// ---------- Actions ----------
$result = null; $error = null;
if ($logged && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) { $error = 'Session expirée, recharge la page.'; }
    elseif (isset($_POST['del_sender'])) {
        $s = jload('senders.json'); unset($s[$_POST['del_sender']]); jsave('senders.json', $s);
    } elseif (isset($_POST['send'])) {
        $result = mr_creer_expedition($_POST);
        if ($result['ok']) {
            if (!empty($_POST['save_sender']) && trim($_POST['e_nom']) !== '') {
                $s = jload('senders.json');
                $key = trim($_POST['e_label'] ?? '') ?: trim($_POST['e_nom']);
                $s[$key] = array_intersect_key($_POST, array_flip(['e_nom','e_societe','e_rue','e_comp','e_cp','e_ville','e_pays','e_tel','e_mail']));
                jsave('senders.json', $s);
            }
            $hist = jload('history.json');
            array_unshift($hist, ['date'=>date('d/m/Y H:i')] + array_diff_key($result, ['ok'=>1]));
            jsave('history.json', array_slice($hist, 0, 200));
        } else { $error = $result['err']; }
    }
}
$senders = $logged ? jload('senders.json') : [];
$history = $logged ? jload('history.json') : [];
$v = fn($k, $d = '') => h($_POST[$k] ?? $d);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Expédition Mondial Relay</title>
<style>
 :root{--c:#96154a;--bg:#f6f4f1;--line:#ddd6cf}
 *{box-sizing:border-box} body{margin:0;font:15px/1.45 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:#222}
 header{background:var(--c);color:#fff;padding:14px 18px;display:flex;justify-content:space-between;align-items:center}
 header a{color:#fff} main{max-width:980px;margin:0 auto;padding:16px}
 .card{background:#fff;border:1px solid var(--line);border-radius:12px;padding:16px;margin-bottom:16px}
 h2{margin:0 0 12px;font-size:17px;color:var(--c)}
 .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px}
 label{display:block;font-size:12px;color:#666;margin-bottom:3px}
 input,select{width:100%;padding:9px 10px;border:1px solid var(--line);border-radius:8px;font:inherit;background:#fff}
 button,.btn{background:var(--c);color:#fff;border:0;border-radius:8px;padding:10px 16px;font:inherit;font-weight:600;cursor:pointer;text-decoration:none;display:inline-block}
 .btn.alt{background:#fff;color:var(--c);border:1px solid var(--c)}
 .err{background:#fde8e8;border:1px solid #f3b4b4;color:#8a1c1c;padding:12px;border-radius:8px;margin-bottom:16px}
 .ok{background:#e8f6ec;border:1px solid #a9dcb6;padding:14px;border-radius:8px;margin-bottom:16px}
 .row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
 table{width:100%;border-collapse:collapse;font-size:13px} td,th{padding:7px;border-bottom:1px solid var(--line);text-align:left}
 .hint{font-size:12px;color:#777;margin-top:6px} #Zone_Widget{margin-top:10px}
 .test{background:#fff4d6;border:1px solid #f0d58a;padding:8px 12px;border-radius:8px;font-size:13px;margin-bottom:16px}
</style>
</head>
<body>
<header><strong>📦 Expédition Mondial Relay</strong><?php if ($logged): ?><a href="?logout">Déconnexion</a><?php endif; ?></header>
<main>
<?php if (!$logged): ?>
  <form method="post" class="card" style="max-width:340px;margin:40px auto">
    <h2>Connexion</h2><label>Mot de passe</label><input type="password" name="pwd" autofocus>
    <p><button name="login" value="1">Entrer</button></p>
  </form>
<?php else: ?>
  <?php if (MR_ENSEIGNE === 'BDTEST13'): ?><div class="test">Mode TEST (BDTEST13) : les étiquettes ne sont pas valables. Mets tes identifiants en haut du fichier.</div><?php endif; ?>
  <?php if ($error): ?><div class="err"><?= h($error) ?></div><?php endif; ?>
  <?php if ($result && $result['ok']): ?>
    <div class="ok">
      <strong>Expédition créée ✔ N° <?= h($result['num']) ?></strong>
      <div class="row" style="margin-top:10px">
        <a class="btn" target="_blank" href="<?= h(label_url($result['url'],'A4')) ?>">Étiquette A4</a>
        <a class="btn alt" target="_blank" href="<?= h(label_url($result['url'],'A5')) ?>">A5</a>
        <a class="btn alt" target="_blank" href="<?= h(label_url($result['url'],'10x15')) ?>">10x15</a>
        <a class="btn alt" target="_blank" href="<?= h(suivi_url($result['num'],$result['dest_cp'])) ?>">Suivi</a>
      </div>
    </div>
  <?php endif; ?>

  <form method="post" id="f">
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">

    <div class="card">
      <h2>Expéditeur</h2>
      <?php if ($senders): ?>
      <div class="row" style="margin-bottom:12px">
        <select id="preset" style="max-width:300px"><option value="">— Expéditeur enregistré —</option>
          <?php foreach ($senders as $k => $s): ?><option value="<?= h($k) ?>"><?= h($k) ?></option><?php endforeach; ?>
        </select>
        <button type="button" class="btn alt" id="delPreset">Supprimer</button>
      </div>
      <?php endif; ?>
      <div class="grid">
        <div><label>Nom affiché sur l'étiquette *</label><input name="e_nom" required maxlength="32" value="<?= $v('e_nom') ?>"></div>
        <div><label>Société / complément nom</label><input name="e_societe" maxlength="32" value="<?= $v('e_societe') ?>"></div>
        <div><label>Adresse (rue) *</label><input name="e_rue" required maxlength="32" value="<?= $v('e_rue') ?>"></div>
        <div><label>Complément d'adresse</label><input name="e_comp" maxlength="32" value="<?= $v('e_comp') ?>"></div>
        <div><label>Code postal *</label><input name="e_cp" required value="<?= $v('e_cp') ?>"></div>
        <div><label>Ville *</label><input name="e_ville" required value="<?= $v('e_ville') ?>"></div>
        <div><label>Pays</label><select name="e_pays"><?php foreach (['FR','BE','LU','ES','NL','DE','PT','IT','AT','PL'] as $c): ?><option <?= ($_POST['e_pays'] ?? 'FR') === $c ? 'selected' : '' ?>><?= $c ?></option><?php endforeach; ?></select></div>
        <div><label>Téléphone *</label><input name="e_tel" required value="<?= $v('e_tel') ?>"></div>
        <div><label>E-mail</label><input name="e_mail" type="email" value="<?= $v('e_mail') ?>"></div>
      </div>
      <div class="row" style="margin-top:10px">
        <label style="margin:0"><input type="checkbox" name="save_sender" value="1" style="width:auto"> Enregistrer cet expéditeur sous le nom :</label>
        <input name="e_label" placeholder="ex. Boutique NatureDex" style="max-width:260px">
      </div>
      <div class="hint">Les colis non retirés reviennent à cette adresse : mets une adresse où tu peux les recevoir.</div>
    </div>

    <div class="card">
      <h2>Destinataire</h2>
      <div class="grid">
        <div><label>Nom *</label><input name="d_nom" required maxlength="32" value="<?= $v('d_nom') ?>"></div>
        <div><label>Société / complément nom</label><input name="d_societe" maxlength="32" value="<?= $v('d_societe') ?>"></div>
        <div><label>Adresse (rue) *</label><input name="d_rue" required maxlength="32" value="<?= $v('d_rue') ?>"></div>
        <div><label>Complément d'adresse</label><input name="d_comp" maxlength="32" value="<?= $v('d_comp') ?>"></div>
        <div><label>Code postal *</label><input name="d_cp" id="d_cp" required value="<?= $v('d_cp') ?>"></div>
        <div><label>Ville *</label><input name="d_ville" required value="<?= $v('d_ville') ?>"></div>
        <div><label>Pays</label><select name="d_pays" id="d_pays"><?php foreach (['FR','BE','LU','ES','NL','DE','PT','IT','AT','PL'] as $c): ?><option <?= ($_POST['d_pays'] ?? 'FR') === $c ? 'selected' : '' ?>><?= $c ?></option><?php endforeach; ?></select></div>
        <div><label>Téléphone (recommandé)</label><input name="d_tel" value="<?= $v('d_tel') ?>"></div>
        <div><label>E-mail (avis de mise à dispo)</label><input name="d_mail" type="email" value="<?= $v('d_mail') ?>"></div>
      </div>
    </div>

    <div class="card">
      <h2>Colis & livraison</h2>
      <div class="grid">
        <div><label>Poids (grammes) *</label><input name="poids" type="number" min="15" required value="<?= $v('poids','500') ?>"></div>
        <div><label>Mode de livraison</label>
          <select name="mode" id="mode">
            <?php foreach (['24R'=>'Point Relais','24L'=>'Point Relais XL','HOM'=>'Domicile','LD1'=>'Domicile (1 livreur, gros colis)'] as $k=>$l): ?>
              <option value="<?= $k ?>" <?= ($_POST['mode'] ?? '24R') === $k ? 'selected' : '' ?>><?= $l ?></option>
            <?php endforeach; ?>
          </select></div>
        <div><label>Référence interne</label><input name="ref" maxlength="15" value="<?= $v('ref') ?>"></div>
      </div>
      <div id="relaisBox">
        <div class="grid" style="margin-top:10px">
          <div><label>N° Point Relais *</label><input name="r_id" id="r_id" value="<?= $v('r_id') ?>"></div>
          <div><label>Pays du Point Relais</label><input name="r_pays" id="r_pays" value="<?= $v('r_pays','FR') ?>"></div>
          <div style="grid-column:span 2"><label>Point Relais choisi</label><input id="r_nom" readonly placeholder="Choisis sur la carte ci-dessous"></div>
        </div>
        <button type="button" class="btn alt" id="loadMap" style="margin-top:10px">Chercher un Point Relais autour du CP destinataire</button>
        <div id="Zone_Widget"></div><input type="hidden" id="Target_Widget">
      </div>
      <p style="margin-top:16px"><button name="send" value="1">Créer l'expédition et l'étiquette</button></p>
    </div>
  </form>

  <?php if ($history): ?>
  <div class="card">
    <h2>Historique</h2>
    <div style="overflow-x:auto"><table>
      <tr><th>Date</th><th>N°</th><th>Expéditeur</th><th>Destinataire</th><th>Mode</th><th></th></tr>
      <?php foreach ($history as $e): ?>
      <tr><td><?= h($e['date']) ?></td><td><?= h($e['num']) ?></td><td><?= h($e['expe']) ?></td><td><?= h($e['dest']) ?></td><td><?= h($e['mode']) ?></td>
        <td><a target="_blank" href="<?= h($e['url']) ?>">Étiquette</a> · <a target="_blank" href="<?= h(suivi_url($e['num'],$e['dest_cp'])) ?>">Suivi</a></td></tr>
      <?php endforeach; ?>
    </table></div>
  </div>
  <?php endif; ?>

  <form method="post" id="delForm"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="del_sender" id="delKey"></form>

  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
  <script src="https://ajax.googleapis.com/ajax/libs/jquery/2.2.4/jquery.min.js"></script>
  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
  <script src="https://widget.mondialrelay.com/parcelshop-picker/jquery.plugin.mondialrelay.parcelshoppicker.min.js"></script>
  <script>
  const SENDERS = <?= json_encode($senders, JSON_UNESCAPED_UNICODE|JSON_HEX_TAG) ?>;
  const f = document.getElementById('f');
  const preset = document.getElementById('preset');
  if (preset) {
    preset.onchange = () => { const s = SENDERS[preset.value]; if (!s) return;
      for (const k in s) if (f.elements[k]) f.elements[k].value = s[k]; };
    document.getElementById('delPreset').onclick = () => {
      if (!preset.value) return; document.getElementById('delKey').value = preset.value; document.getElementById('delForm').submit(); };
  }
  const mode = document.getElementById('mode'), box = document.getElementById('relaisBox');
  const toggle = () => { const r = ['24R','24L'].includes(mode.value); box.style.display = r ? '' : 'none'; document.getElementById('r_id').required = r; };
  mode.onchange = toggle; toggle();
  document.getElementById('loadMap').onclick = () => {
    const cp = document.getElementById('d_cp').value.trim(), pays = document.getElementById('d_pays').value;
    if (!cp) { alert('Renseigne d\'abord le code postal du destinataire.'); return; }
    $('#Zone_Widget').empty().MR_ParcelShopPicker({
      Target: '#Target_Widget', Brand: <?= json_encode(MR_MARQUE) ?>, Country: pays, PostCode: cp,
      ColLivMod: mode.value, NbResults: '7', Responsive: true, ShowResultsOnMap: true,
      OnParcelShopSelected: d => {
        document.getElementById('r_id').value = d.ID; document.getElementById('r_pays').value = d.Pays;
        document.getElementById('r_nom').value = [d.Nom, d.Adresse1, d.CP, d.Ville].filter(Boolean).join(' – ');
      }
    });
  };
  </script>
<?php endif; ?>
</main>
</body>
</html>
