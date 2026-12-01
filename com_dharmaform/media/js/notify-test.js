/* Кнопка «Отправить тест» в настройках компонента: запрос к admin-задаче notify.test, итог по каждому получателю. */
document.addEventListener('click', (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-dharmaform-test]') : null;

    if (!button) {
        return;
    }

    const box = button.parentElement.querySelector('[data-dharmaform-test-result]');
    const show = (items) => {
        box.textContent = '';
        items.forEach((item) => {
            const line = document.createElement('div');
            line.className = item.ok ? 'text-success' : 'text-danger';
            line.textContent = (item.ok ? '✓ ' : '✗ ') + (item.to ? item.to + ': ' : '') + item.text;
            box.appendChild(line);
        });
    };

    button.disabled = true;
    box.textContent = '…';

    const body = new URLSearchParams({ channel: button.dataset.channel, [button.dataset.token]: '1' });
    fetch(button.dataset.url, { method: 'POST', body, headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then((r) => r.json())
        .then((json) => show(json.success ? json.data.items : [{ ok: false, to: '', text: json.message || 'Error' }]))
        .catch(() => show([{ ok: false, to: '', text: 'Network error' }]))
        .finally(() => { button.disabled = false; });
});

document.addEventListener('click', async (event) => {
    const button = event.target instanceof Element ? event.target.closest('[data-dharmaform-chats]') : null;
    if (!button) { return; }

    const select = document.getElementById(button.dataset.field);
    const result = button.parentElement.querySelector('[data-dharmaform-chats-result]');
    if (!select || !result) { return; }
    button.disabled = true;
    result.textContent = '…';
    const body = new URLSearchParams({ channel: button.dataset.channel, [button.dataset.token]: '1' });
    try {
        const response = await fetch('index.php?option=com_dharmaform&task=notify.chats&format=json', {
            method: 'POST', headers: { Accept: 'application/json' }, body, credentials: 'same-origin',
        });
        const json = await response.json();
        if (!json.success) { throw new Error(json.message || 'Error'); }
        const current = new Set(Array.from(select.options).map((option) => option.value));
        const choices = Object.entries(json.data.chats).filter(([value]) => !current.has(value))
            .map(([value, label]) => ({ value, label, selected: false }));
        const widget = select.closest('joomla-field-fancy-select')?.choicesInstance;
        if (widget) {
            widget.setChoices(choices, 'value', 'label', false);
        } else {
            choices.forEach(({ value, label }) => select.add(new Option(label, value)));
        }
        result.textContent = json.data.message || '';
    } catch (error) {
        result.textContent = error.message;
    } finally {
        button.disabled = false;
    }
});
