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

/* Permet la réorganisation des commandes dans l'équipement */
$("#table_cmd").sortable({
	axis: "y",
	cursor: "move",
	items: ".cmd",
	placeholder: "ui-state-highlight",
	tolerance: "intersect",
	forcePlaceholderSize: true
})

/* Fonction permettant l'affichage des commandes dans l'équipement */
function addCmdToTable(_cmd) {
	if (!isset(_cmd)) {
		var _cmd = {configuration: {}}
	}
	if (!isset(_cmd.configuration)) {
		_cmd.configuration = {}
	}
	var tr = '<tr class="cmd" data-cmd_id="' + init(_cmd.id) + '">'
	tr += '<td class="hidden-xs">'
	tr += '<span class="cmdAttr" data-l1key="id"></span>'
	tr += '</td>'
	tr += '<td>'
	tr += '<div class="input-group">'
	tr += '<input class="cmdAttr form-control input-sm roundedLeft" data-l1key="name" placeholder="{{Nom de la commande}}">'
	tr += '<span class="input-group-btn"><a class="cmdAction btn btn-sm btn-default" data-l1key="chooseIcon" title="{{Choisir une icône}}"><i class="fas fa-icons"></i></a></span>'
	tr += '<span class="cmdAttr input-group-addon roundedRight" data-l1key="display" data-l2key="icon" style="font-size:19px;padding:0 5px 0 0!important;"></span>'
	tr += '</div>'
	tr += '<select class="cmdAttr form-control input-sm" data-l1key="value" style="display:none;margin-top:5px;" title="{{Commande info liée}}">'
	tr += '<option value="">{{Aucune}}</option>'
	tr += '</select>'
	tr += '</td>'
	tr += '<td>'
	tr += '<span class="type" type="' + init(_cmd.type) + '">' + jeedom.cmd.availableType() + '</span>'
	tr += '<span class="subType" subType="' + init(_cmd.subType) + '"></span>'
	tr += '</td>'
	tr += '<td>'
	tr += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="isVisible" checked/>{{Afficher}}</label> '
	tr += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="isHistorized" checked/>{{Historiser}}</label> '
	tr += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="display" data-l2key="invertBinary"/>{{Inverser}}</label> '
	tr += '<div style="margin-top:7px;">'
	tr += '<input class="tooltips cmdAttr form-control input-sm" data-l1key="configuration" data-l2key="minValue" placeholder="{{Min}}" title="{{Min}}" style="width:30%;max-width:80px;display:inline-block;margin-right:2px;">'
	tr += '<input class="tooltips cmdAttr form-control input-sm" data-l1key="configuration" data-l2key="maxValue" placeholder="{{Max}}" title="{{Max}}" style="width:30%;max-width:80px;display:inline-block;margin-right:2px;">'
	tr += '<input class="tooltips cmdAttr form-control input-sm" data-l1key="unite" placeholder="{{Unité}}" title="{{Unité}}" style="width:30%;max-width:80px;display:inline-block;margin-right:2px;">'
	tr += '</div>'
	tr += '</td>'
	tr += '<td>'
	if (is_numeric(_cmd.id)) {
		tr += '<a class="btn btn-default btn-xs cmdAction" data-action="configure"><i class="fas fa-cogs"></i></a> '
		tr += '<a class="btn btn-default btn-xs cmdAction" data-action="test"><i class="fas fa-rss"></i> {{Tester}}</a>'
	}
	tr += '<i class="fas fa-minus-circle pull-right cmdAction cursor" data-action="remove" title="{{Supprimer la commande}}"></i></td>'
	tr += '</tr>'
	$('#table_cmd tbody').append(tr)
	var tr = $('#table_cmd tbody tr').last()
	jeedom.eqLogic.buildSelectCmd({
		id:  $('.eqLogicAttr[data-l1key=id]').value(),
		filter: {type: 'info'},
		error: function (error) {
			$('#div_alert').showAlert({message: error.message, level: 'danger'})
		},
		success: function (result) {
			tr.find('.cmdAttr[data-l1key=value]').append(result)
			tr.setValues(_cmd, '.cmdAttr')
			jeedom.cmd.changeType(tr, init(_cmd.subType))
		}
	})
}


$(".eqLogicAttr[data-l1key=configuration][data-l2key=numero]").on('change keyup', function(e) {
	var currentNumber = $(this).val();
	if(isValidNumber(currentNumber)) {
		$(this).attr("style", "border: green solid 1px !important");
	} else {
		$(this).attr("style", "border: red solid 1px !important");
	}
});

function isValidNumber(p) {
	var phoneRe = /^[+]{1}[\d]{5,14}$/;
	return phoneRe.test(p);
}

$("#modalContacts").on("click", function(e) {
	e.preventDefault();
	$('#md_modal').dialog({title: "{{Contacts}}"});
	$('#md_modal').load('index.php?v=d&plugin=signal&modal=modal.contacts&eqLogic_id=' + $(".eqLogicAttr[data-l1key=id]").val()).dialog('open');
});

// QR code de liaison : récupéré par jeedom, l'API n'étant accessible qu'en local
$("#bt_signalQrCode").off('click').on("click", function(e) {
	e.preventDefault();
	$('#md_modal').dialog({title: "{{Associer mon téléphone avec l'Api}}"});
	$('#md_modal').load('index.php?v=d&plugin=signal&modal=modal.qrcode&eqLogic_id=' + $(".eqLogicAttr[data-l1key=id]").val()).dialog('open');
});

function printEqLogic(_eqLogic) {
	let eqLogic = _eqLogic.id;
	// un équipement nouvellement créé ou non lié à Signal n'a pas d'entrée dans paramsSignal
	let params = (typeof paramsSignal !== 'undefined' && paramsSignal !== null && paramsSignal[eqLogic] !== undefined) ? paramsSignal[eqLogic] : {};
	let colorCheck = (params['colorCheck'] !== undefined) ? params['colorCheck'] : 'red';
	let classCheck = (params['classCheck'] !== undefined) ? params['classCheck'] : 'fa-times-circle';

	$('.checkNumberLinked').removeClass("fa-check-circle").removeClass("fa-times-circle");
	$('.checkNumberLinked').attr('style', "color: " + colorCheck + " !important").addClass(classCheck);

	if(params['listSignalGroups'] !== undefined && colorCheck != "red") {
		$('.divSignalGroups').show();
		$('.resultSignalGroups').html('<i class="fa fa-sync getSignalGroups" aria-hidden="true" title="{{Synchroniser les groupes}}"></i> ' + params['listSignalGroups']);
		bindSync();
		bindCopyGroupId();
	} else {
		$('.divSignalGroups').hide();
		$('.resultSignalGroups').text("");
	}

}

// copie de l'identifiant d'un groupe (group.xxx), à utiliser dans l'option "recipients" d'un envoi par code
function bindCopyGroupId() {
	$('.bt_copySignalGroupId').off('click').on('click', function(e) {
		e.preventDefault();
		copySignalText($(this).attr('data-group_id'));
	});
}

function copySignalText(_text) {
	let notify = function(_ok) {
		let alert = {message: (_ok) ? '{{Identifiant du groupe copié}} : ' + _text : '{{Copie impossible, identifiant du groupe}} : ' + _text, level: (_ok) ? 'success' : 'warning'};
		if (typeof jeedomUtils !== 'undefined' && typeof jeedomUtils.showAlert === 'function') {
			jeedomUtils.showAlert(alert);
		} else {
			$('#div_alert').showAlert(alert);
		}
	};
	// navigator.clipboard n'existe qu'en https ou localhost : copie de secours pour un accès en http
	if (navigator.clipboard && window.isSecureContext) {
		navigator.clipboard.writeText(_text).then(function() { notify(true); }, function() { notify(false); });
		return;
	}
	let textarea = document.createElement('textarea');
	textarea.value = _text;
	textarea.style.position = 'fixed';
	textarea.style.opacity = '0';
	document.body.appendChild(textarea);
	textarea.select();
	let ok = false;
	try {
		ok = document.execCommand('copy');
	} catch (e) {
	}
	document.body.removeChild(textarea);
	notify(ok);
}

function bindSync() {
	$('.getSignalGroups').off('click').on('click', function(e) {
		e.preventDefault();
		$.ajax({
			type: "POST",
			url: "plugins/signal/core/ajax/signal.ajax.php",
			data: {
				action: "getSignalGroups",
				eqLogic: $(".eqLogicAttr[data-l1key=id]").val()
			},
			dataType: 'json',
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
				} else {
					console.log(data.result);
					location.reload();
				}
			}
		});
	});
}