/* Editor a blocchi: schema a sinistra, impostazioni del blocco a destra. Niente trascinamento. */
(function () {
	'use strict';
	var root = document.getElementById('gifm-flow');
	if (!root) {
		return;
	}
	var data = window.gifmFlow;
	var form = root.closest('form');
	var canvas = document.getElementById('gifm-canvas');
	var panel = document.getElementById('gifm-panel');
	var mail = document.getElementById('gifm-mail');
	var subject = document.getElementById('gifm-subject');
	var steps = data.steps || [];
	var selected = 'trigger';
	var menu = null;
	var dirty = false;

	var TYPES = {email: 'Email', wait: 'Aspetta', coupon: 'Crea coupon', list: 'Lista', condition: 'Condizione', end: 'Fine'};

	function el(tag, attrs, children) {
		var node = document.createElement(tag);
		Object.keys(attrs || {}).forEach(function (key) {
			if (key === 'onclick' || key === 'oninput' || key === 'onchange') {
				node[key] = attrs[key];
			} else {
				node.setAttribute(key, attrs[key]);
			}
		});
		[].concat(children || []).forEach(function (child) {
			if (child !== null) {
				node.appendChild(typeof child === 'string' ? document.createTextNode(child) : child);
			}
		});
		return node;
	}

	function newStep(type) {
		var step = {id: Math.random().toString(16).slice(2, 10).padEnd(8, '0'), type: type};
		var defaults = {
			email: {subject: '', body: ''},
			wait: {amount: 2, unit: 'days'},
			coupon: {percent: 10, days: 30},
			list: {'do': 'add', list: ''},
			condition: {test: 'bought_since', value: '', yes: [], no: []}
		};
		return Object.assign(step, defaults[type] || {});
	}

	function find(id, list) {
		list = list || steps;
		for (var i = 0; i < list.length; i++) {
			if (list[i].id === id) {
				return {step: list[i], list: list, index: i};
			}
			if (list[i].type === 'condition') {
				var found = find(id, list[i].yes) || find(id, list[i].no);
				if (found) {
					return found;
				}
			}
		}
		return null;
	}

	function summary(step) {
		if (step.type === 'email') {
			return step.subject || '(senza oggetto)';
		}
		if (step.type === 'wait') {
			return step.amount + (step.unit === 'days' ? ' giorni' : ' ore');
		}
		if (step.type === 'coupon') {
			return 'sconto ' + step.percent + '%, valido ' + step.days + ' giorni';
		}
		if (step.type === 'list') {
			return (step['do'] === 'add' ? 'aggiungi a ' : 'togli da ') + (step.list || '…');
		}
		if (step.type === 'condition') {
			return data.conditions[step.test] + (step.value ? ': ' + step.value : '') + '?';
		}
		return 'il percorso si ferma qui';
	}

	/* ---- editor dell'email ---- */

	function visual() {
		var editor = window.tinymce && window.tinymce.get('gifmstep');
		return editor && !editor.isHidden() ? editor : null;
	}

	function readMail() {
		var found = find(selected);
		if (!found || found.step.type !== 'email') {
			return;
		}
		var editor = visual();
		var area = document.getElementById('gifmstep');
		found.step.body = editor ? window.switchEditors.pre_wpautop(editor.getContent()) : area.value;
		found.step.subject = subject.value;
	}

	function writeMail(step) {
		var editor = window.tinymce && window.tinymce.get('gifmstep');
		document.getElementById('gifmstep').value = step.body;
		if (editor && !editor.isHidden()) {
			editor.setContent(window.switchEditors.wpautop(step.body));
		}
		subject.value = step.subject;
	}

	/* ---- disegno ---- */

	function select(id) {
		readMail();
		selected = id;
		menu = null;
		draw();
		drawPanel();
	}

	function changed() {
		dirty = true;
		draw();
	}

	function plus(list, index) {
		var key = list;
		var box = el('div', {'class': 'gifm-plus'});
		box.appendChild(el('button', {type: 'button', 'class': 'gifm-add', title: 'Aggiungi un blocco', onclick: function () {
			menu = menu && menu.list === key && menu.index === index ? null : {list: key, index: index};
			draw();
		}}, '+'));
		if (menu && menu.list === key && menu.index === index) {
			box.appendChild(el('div', {'class': 'gifm-menu'}, Object.keys(TYPES).map(function (type) {
				return el('button', {type: 'button', 'class': 'button', 'data-type': type, onclick: function () {
					readMail();
					var step = newStep(type);
					list.splice(index, 0, step);
					dirty = true;
					select(step.id);
				}}, TYPES[type]);
			})));
		}
		return box;
	}

	function move(id, delta) {
		readMail();
		var found = find(id);
		var to = found.index + delta;
		if (to < 0 || to >= found.list.length) {
			return;
		}
		found.list.splice(found.index, 1);
		found.list.splice(to, 0, found.step);
		changed();
	}

	function remove(id) {
		var found = find(id);
		var step = found.step;
		var full = step.type === 'email' || (step.type === 'condition' && (step.yes.length || step.no.length));
		if (full && !window.confirm('Togliere il blocco e tutto quello che contiene?')) {
			return;
		}
		readMail();
		found.list.splice(found.index, 1);
		dirty = true;
		if (!find(selected)) {
			selected = 'trigger';
		}
		draw();
		drawPanel();
	}

	function card(step) {
		var tool = function (label, title, fn) {
			return el('button', {type: 'button', title: title, onclick: function (event) {
				event.stopPropagation();
				fn();
			}}, label);
		};
		return el('div', {'class': 'gifm-card gifm-' + step.type + (selected === step.id ? ' is-selected' : ''), 'data-id': step.id, tabindex: '0', onclick: function () {
			select(step.id);
		}}, [
			el('div', {'class': 'gifm-text'}, [el('strong', {}, TYPES[step.type]), el('span', {}, summary(step))]),
			el('div', {'class': 'gifm-tools'}, [
				tool('↑', 'Sposta su', function () { move(step.id, -1); }),
				tool('↓', 'Sposta giù', function () { move(step.id, 1); }),
				tool('×', 'Togli', function () { remove(step.id); })
			])
		]);
	}

	function branch(list) {
		var nodes = [plus(list, 0)];
		list.forEach(function (step, i) {
			nodes.push(card(step));
			if (step.type === 'condition') {
				nodes.push(el('div', {'class': 'gifm-branches'}, [
					el('div', {'class': 'gifm-branch gifm-yes'}, [el('em', {}, 'SÌ')].concat(branch(step.yes))),
					el('div', {'class': 'gifm-branch gifm-no'}, [el('em', {}, 'NO')].concat(branch(step.no)))
				]));
			}
			nodes.push(plus(list, i + 1));
		});
		return nodes;
	}

	function draw() {
		canvas.textContent = '';
		canvas.appendChild(el('div', {'class': 'gifm-card gifm-trigger' + (selected === 'trigger' ? ' is-selected' : ''), tabindex: '0', onclick: function () {
			select('trigger');
		}}, el('div', {'class': 'gifm-text'}, [el('strong', {}, 'Quando'), el('span', {}, data.trigger)])));
		branch(steps).forEach(function (node) {
			canvas.appendChild(node);
		});
	}

	function field(label, input) {
		return el('p', {}, el('label', {}, [el('span', {'class': 'gifm-label'}, label), input]));
	}

	function input(step, key, type) {
		return el('input', {type: type || 'text', value: step[key], oninput: function () {
			step[key] = this.value;
			changed();
		}});
	}

	function choice(step, key, options) {
		var node = el('select', {onchange: function () {
			step[key] = this.value;
			changed();
			drawPanel();
		}}, Object.keys(options).map(function (value) {
			return el('option', {value: value}, options[value]);
		}));
		node.value = step[key];
		return node;
	}

	function drawPanel() {
		var found = selected === 'trigger' ? null : find(selected);
		var trigger = document.getElementById('gifm-trigger');
		panel.textContent = '';
		trigger.hidden = !!found;
		mail.hidden = !found || found.step.type !== 'email';
		if (!found) {
			return;
		}
		var step = found.step;
		panel.appendChild(el('h2', {}, TYPES[step.type]));
		if (step.type === 'email') {
			writeMail(step);
		} else if (step.type === 'wait') {
			panel.appendChild(field('Quanto', input(step, 'amount', 'number')));
			panel.appendChild(field('Unità', choice(step, 'unit', {hours: 'ore', days: 'giorni'})));
		} else if (step.type === 'coupon') {
			panel.appendChild(field('Sconto %', input(step, 'percent', 'number')));
			panel.appendChild(field('Valido per giorni', input(step, 'days', 'number')));
			panel.appendChild(el('p', {'class': 'description'}, 'Crea un codice nuovo, personale e monouso. Scrivi {{coupon}} in un\'email successiva.'));
		} else if (step.type === 'list') {
			panel.appendChild(field('Azione', choice(step, 'do', {add: 'Aggiungi alla lista', remove: 'Togli dalla lista'})));
			panel.appendChild(field('Nome della lista', input(step, 'list')));
		} else if (step.type === 'condition') {
			panel.appendChild(field('Domanda', choice(step, 'test', data.conditions)));
			if (['bought_product', 'bought_category', 'orders_min', 'in_list'].indexOf(step.test) !== -1) {
				panel.appendChild(field('Valore', input(step, 'value')));
			}
			if (step.test === 'opened' || step.test === 'clicked') {
				panel.appendChild(el('p', {'class': 'description'}, 'Vale solo per chi ha acconsentito al tracciamento: per gli altri la risposta è No. Metti prima un blocco «Aspetta».'));
			}
		} else {
			panel.appendChild(el('p', {}, 'Il percorso si ferma qui.'));
		}
	}

	subject.addEventListener('input', function () {
		var found = find(selected);
		if (found && found.step.type === 'email') {
			found.step.subject = this.value;
			changed();
		}
	});
	form.addEventListener('input', function () {
		dirty = true;
	});
	form.addEventListener('submit', function (event) {
		readMail();
		document.getElementById('gifm-steps').value = JSON.stringify(steps);
		var found = find(selected);
		document.getElementById('gifm-step-id').value = found ? found.step.id : '';
		if (!event.submitter || event.submitter.value !== 'preview') {
			dirty = false;
		}
	});
	window.addEventListener('beforeunload', function (event) {
		if (dirty) {
			event.preventDefault();
			event.returnValue = '';
		}
	});

	// Si parte dalla prima email, quando l'editor è pronto.
	draw();
	drawPanel();
	var first = data.open && find(data.open) ? data.open : (steps.filter(function (s) { return s.type === 'email'; })[0] || {}).id;
	window.addEventListener('load', function () {
		if (first) {
			window.setTimeout(function () { select(first); dirty = false; }, 300);
		}
	});
}());
