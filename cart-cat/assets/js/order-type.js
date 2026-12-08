(() => {
	'use strict';

	const field = document.getElementById('cart-cat-order-type');
	if (!field) return;

	const select = field.querySelector('select');
	const button = field.querySelector('button');
	const status = field.querySelector('[role="status"]');
	let saved = select.value;
	let saving = false;

	function syncButton() {
		button.disabled = saving || select.value === saved;
	}

	select.addEventListener('change', () => {
		status.textContent = '';
		syncButton();
	});

	button.addEventListener('click', async () => {
		if (saving || select.value === saved) return;
		const orderType = select.value;
		saving = true;
		select.disabled = true;
		status.textContent = '';
		syncButton();
		try {
			const response = await fetch(field.dataset.url, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': field.dataset.nonce },
				body: JSON.stringify({ order_type: orderType }),
			});
			const result = await response.json();
			if (!response.ok || result.order_type !== orderType) {
				status.textContent = result.message || field.dataset.failed;
				return;
			}
			saved = orderType;
			status.textContent = field.dataset.saved;
		} catch {
			status.textContent = field.dataset.failed;
		} finally {
			saving = false;
			select.disabled = false;
			syncButton();
		}
	});
})();
