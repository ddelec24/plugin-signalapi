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

require_once dirname(__FILE__) . '/../../../core/php/core.inc.php';
include_file('core', 'authentification', 'php');
if (!isConnect()) {
	include_file('desktop', '404', 'php');
	die();
}

// Mode de l'API : json-rpc-native (réception temps réel), ou normal sur ARM 32 bits
$isJsonRpcMode = signal::isJsonRpcMode();
$isDeamonNeeded = signal::isDeamonNeeded();

// Vérifie si docker signal actif
$dockerContainer = eqLogic::byLogicalId('1::signal', 'docker2');
$colorCheck = "red";
$classCheck = "fa-times-circle";

if(is_object($dockerContainer)) {
	$info = $dockerContainer->getCmd(null, 'state');
	//log::add('signal', 'debug', "Etat du container docker signal: " . $info->execCmd());
	if(is_object($info) && $info->execCmd() == "running") {
		$colorCheck = "green";
		$classCheck = "fa-check-circle";
	}
}

$isDockerRunning = trim(shell_exec(system::getCmdSudo() . ' pidof dockerd'));

?>

<form class="form-horizontal">
	<div class="form-group errorDockerRunning" style="display: none">
		<div class="col-md-2"></div>
		<div class="col-md-8 alert alert-danger center">{{Le service docker ne paraît pas actif. Si vous venez juste d&apos;installer les dépendances et voyez ce message, merci de patienter 5 minutes et rafraîchir la page. Si Docker n&apos;était pas installé sur votre machine, il faudra sûrement redémarrer pour finaliser l&apos;installation !}}</div>
		<div class="col-md-2"></div>
	</div>
	<fieldset>
		<div class="form-group">
			<label class="col-md-4 control-label">{{Port utilisé pour le docker}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Ne changez que si vous avez des difficultés (port déjà utilisé, accès refusé...), 8099 par défaut}}"></i></sup>
			</label>
			<div class="col-md-4">
				<input class="configKey form-control" data-l1key="port" type="number" step="1" min="1024" max="65535" />
			</div>
		</div>
		<hr />
		
		<div class="form-group">
			<label class="col-md-4 control-label">{{Mode de l'API}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Déterminé automatiquement selon l'architecture de la box}}"></i></sup>
			</label>
			<div class="col-md-7">
				<?php if ($isJsonRpcMode) { ?>
					<span class="label label-success">json-rpc-native</span> {{Réception des messages en temps réel}}
				<?php } else { ?>
					<span class="label label-warning">normal</span> {{ARM 32 bits : pas de réception en temps réel, les messages sont récupérés une fois par jour}}
				<?php } ?>
			</div>
		</div>

		
		<div class="form-group">
			<label class="col-md-4 control-label">{{Etat du service API}}
				<sup><i class="fas fa-question-circle tooltips" title="{{Grâce au plugin Docker Management de jeedom, l'api Signal est accessible dans un container docker}}"></i></sup>
			</label>
			<div class="col-md-7">
				<i class="fas fa-lg <?=$classCheck?>" style=" color: <?=$colorCheck?>"></i> <br /><br /> <a class="btn btn-warning" id="btnInstallSignalDocker">{{Installation/Réinstallation du service}}</a>
			</div>
		</div>


	</fieldset>
</form>


<?php if (!$isDeamonNeeded) { ?>
<style>
	/* démon inutile (ARM 32 bits ou aucun numéro configuré) : on masque son encart pour ne pas afficher un NOK trompeur */
	.col-md-6:has(> .panel #div_plugin_deamon) {
		display: none !important;
	}
	.row:has(#div_plugin_deamon) > .col-md-6:has(#div_plugin_dependancy) {
		width: 100% !important;
	}
</style>
<?php } ?>

<script>

	if("<?=$isDockerRunning?>" == "")
		$('.errorDockerRunning').show();

	var signalIsDeamonNeeded = <?= ($isDeamonNeeded) ? 'true' : 'false' ?>;

	function signalLoading(_show) {
		_show ? domUtils.showLoading() : domUtils.hideLoading();
	}

	$('#btnInstallSignalDocker').off('click').on('click', function() {
		var btn = $(this);
		if (btn.hasClass('disabled')) {
			return;
		}
		var btnHtml = btn.html();
		btn.addClass('disabled').html('<i class="fas fa-spinner fa-spin"></i> {{Installation en cours...}}');
		$('#div_alert').showAlert({
			message: "{{Installation du service en cours, merci de patienter. Le premier téléchargement de l'image Docker peut prendre plusieurs minutes.}}",
			level: 'warning'
		});
		signalLoading(true);
		if (signalIsDeamonNeeded) {
			jeedom.plugin.deamonStop({id: 'signal'});
		}
		$.ajax({
			type: "POST",
			url: "plugins/signal/core/ajax/signal.ajax.php",
			data: {
				action: "installSignalDocker"
			},
			dataType: 'json',
			timeout: 900000, // téléchargement de l'image possible
			global: false,
			error: function(request, status, error) {
				handleAjaxError(request, status, error);
			},
			success: function(data) {
				if (data.state != 'ok') {
					$('#div_alert').showAlert({
						message: data.result,
						level: 'danger'
					});
					return;
				}
				if (window.toastr && typeof window.toastr.clear === "function") {
					window.toastr.clear()
				}
				var infoDeamon = signalIsDeamonNeeded ? "{{Merci de patienter, le démon devrait démarrer sous peu.}}" : "{{Le démon n'a pas besoin de démarrer. Tout est opérationnel.}}";
				$('#div_alert').showAlert({
					message: '{{Mise en route réussie. }}' + infoDeamon,
					level: 'success'
				});
				if (signalIsDeamonNeeded) {
					jeedom.plugin.deamonStart({id: 'signal'});
				}
				$('.pluginDisplayCard[data-plugin_id=' + $('#span_plugin_id').text() + ']').click();
			},
			complete: function() {
				signalLoading(false);
				btn.removeClass('disabled').html(btnHtml);
			}
		});
	});

</script>
