(function () {
	'use strict';

	const form = document.querySelector('.sflc-form-picker');
	if (!form) {
		return;
	}

	const select = form.querySelector('#sflc-source');
	const picker = form.querySelector('.sflc-picker');
	const search = picker.querySelector('#sflc-form-search');
	const options = picker.querySelector('.sflc-picker-options');
	const submit = form.querySelector('[type="submit"]');
	const noMatch = picker.querySelector('.sflc-picker-nomatch');
	const empty = picker.querySelector('.sflc-picker-empty');

	const fragment = document.createDocumentFragment();
	const choices = Array.from(select.querySelectorAll('optgroup option'), (option) => {
		const builder = option.parentElement.label;
		const card = document.createElement('label');
		card.className = 'sflc-picker-card';

		const radio = document.createElement('input');
		radio.type = 'radio';
		radio.required = true;
		radio.name = select.name;
		radio.value = option.value;
		radio.checked = option.selected;

		const text = document.createElement('span');
		text.className = 'sflc-picker-copy';
		const name = document.createElement('strong');
		name.textContent = option.label;
		const provider = document.createElement('small');
		provider.textContent = builder;
		text.append(name, provider);
		card.append(radio, text);
		fragment.appendChild(card);

		return { card, radio, terms: (option.label + ' ' + builder).toLocaleLowerCase() };
	});

	function updateSubmit() {
		submit.disabled = !choices.some(({ radio }) => radio.checked && !radio.disabled);
	}

	function filterForms() {
		const query = search.value.trim().toLocaleLowerCase();
		let matches = 0;
		choices.forEach(({ card, radio, terms }) => {
			const visible = terms.includes(query);
			card.hidden = !visible;
			radio.disabled = !visible;
			if (visible) {
				matches++;
			}
		});
		noMatch.hidden = matches > 0;
		options.hidden = matches === 0;
		updateSubmit();
	}

	options.appendChild(fragment);
	select.disabled = true;
	form.querySelector('.sflc-picker-fallback').hidden = true;
	form.classList.add('has-search');
	picker.hidden = false;

	if (choices.length === 0) {
		picker.querySelector('.sflc-picker-search').hidden = true;
		options.hidden = true;
		empty.hidden = false;
		updateSubmit();
		return;
	}

	search.addEventListener('input', filterForms);
	search.addEventListener('keydown', (event) => {
		if (event.key === 'Enter') {
			event.preventDefault();
			const first = choices.find(({ radio }) => !radio.disabled);
			if (first) {
				first.radio.focus();
			}
		}
	});
	options.addEventListener('change', updateSubmit);
	filterForms();
})();
