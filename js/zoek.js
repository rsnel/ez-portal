// suggestions in the search box (#q) of index.php while typing: the list
// comes from search.php (for the part after the last comma); choosing a
// suggestion shows that schedule at once
$(function () {
	var q = document.getElementById('q');
	if (!q || !q.form) return;
	var list = document.createElement('datalist');
	list.id = 'q-suggesties';
	document.body.appendChild(list);
	q.setAttribute('list', list.id);
	q.setAttribute('autocomplete', 'off');
	var wk = q.form.elements['wk'] ? q.form.elements['wk'].value : '';

	var timer = null, asked = '', values = [];
	function ask() {
		var term = q.value;
		if (term == asked) return;
		asked = term;
		if (term.replace(/.*,/, '').trim() == '') {
			list.innerHTML = '';
			values = [];
			return;
		}
		fetch('search.php?term=' + encodeURIComponent(term) + '&wk=' + encodeURIComponent(wk),
				{ credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (items) {
				if (q.value != term) return;	// typed on in the meantime
				list.innerHTML = '';
				values = [];
				items.forEach(function (it) {
					var o = document.createElement('option');
					o.value = it.value;
					o.label = it.label;
					o.textContent = it.label;
					list.appendChild(o);
					values.push(it.value);
				});
			})
			.catch(function () {});
	}

	q.addEventListener('input', function (e) {
		// a suggestion was chosen: show it
		if (!e.inputType || e.inputType == 'insertReplacementText') {
			if (values.indexOf(q.value) >= 0) {
				q.form.submit();
				return;
			}
		}
		clearTimeout(timer);
		timer = setTimeout(ask, 150);
	});
});
