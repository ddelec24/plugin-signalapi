<?php
/* This file is part of Jeedom.
*
* Jeedom is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* Jeedom is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
* GNU General Public License for more details.
*
* You should have received a copy of the GNU General Public License
* along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
*/

if (!isConnect('admin')) {
	throw new Exception('{{401 - Accès non autorisé}}');
}

$eqLogic = signal::byId(init('eqLogic_id'));
if (!is_object($eqLogic)) {
	throw new Exception('{{Equipement introuvable}} : ' . init('eqLogic_id'));
}

// L'API n'est accessible que localement : le QR code est récupéré par jeedom puis affiché ici
$qrcode = '';
$error = '';
try {
	$qrcode = signal::callApi('GET', '/v1/qrcodelink?device_name=' . rawurlencode('signal-api' . $eqLogic->getId()));
} catch (Exception $e) {
	$error = $e->getMessage();
	log::add('signal', 'error', '[QRCODE] ' . $error);
}
?>

<div class="text-center">
	<?php if ($error == '') { ?>
		<p>{{Sur le smartphone du numéro}} <strong><?= htmlspecialchars($eqLogic->getConfiguration('numero')) ?></strong> : {{Paramètres > Appareils reliés > Relier un nouvel appareil, puis scannez ce QR code.}}</p>
		<p><small>{{Ce QR code est à usage unique.}}</small></p>
		<img src="data:image/png;base64,<?= base64_encode($qrcode) ?>" alt="QR code" style="max-width:100%;background:#fff;padding:10px;" />
	<?php } else { ?>
		<div class="alert alert-danger">{{Impossible de générer le QR code}} : <?= htmlspecialchars($error) ?></div>
	<?php } ?>
</div>
