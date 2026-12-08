(function () {
	'use strict';
	const maxItems = 100;
	const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
	const shortcut = (number) => number < 10 ? String(number) : alphabet[number - 10] || '';

	window.CartCatFormOrders = {
		create({ root, $, api, el, button, message, uid, searchCatalog, onStart, onActivate, onAdd, canAdd, canSwitch, getQuantity }) {
			const manager = $('cc-form-patterns');
			const layout = $('cc-order-layout');
			const list = $('cc-form-patterns-list');
			const editor = $('cc-form-pattern-editor');
			const nameField = $('cc-form-pattern-name');
			const orderType = $('cc-form-pattern-order-type');
			const fulfillment = $('cc-form-pattern-fulfillment');
			const labels = (select) => Object.fromEntries([...select.options].map(({ value, textContent }) => [value, textContent]));
			const orderTypes = labels(orderType), fulfillmentTypes = labels(fulfillment);
			const numberStart = $('cc-form-pattern-number-start');
			const search = $('cc-form-pattern-search');
			const results = $('cc-form-pattern-results');
			const searchStatus = $('cc-form-pattern-search-status');
			const editorItems = $('cc-form-pattern-items');
			const reorderStatus = $('cc-form-reorder-status');
			const grid = $('cc-form-product-grid');
			const status = $('cc-form-product-status');
			const shortcutHelp = $('cc-form-shortcut-help');
			const shortcutInstruction = shortcutHelp.textContent;
			const context = $('cc-form-context');
			const navigation = $('cc-form-open-patterns');
			const newPattern = $('cc-form-new-pattern');
			const report = (text, tone) => message('cc-form-patterns-message', text, tone);
			const creationRequests = new Map();
			let patterns = [], active = null, hasOrder = false, tiles = [];
			let listRequest, initialization = 0;
			let editing = null, items = [], saving = false;
			let searchTimer, searchRequest;
			let selectedHandle = null, pointerDrag = null, lastDraggedHandle = null;

			function sync() {
				if (!navigation.hidden) navigation.disabled = saving || (!layout.hidden && !canSwitch());
				if (active) {
					const instruction = $('cc-customer-details').hidden ? 'Choose or add a customer to enable the product buttons and shortcuts.' : shortcutInstruction;
					if (shortcutHelp.textContent !== instruction) shortcutHelp.textContent = instruction;
				}
				const enabled = !layout.hidden && !$('cc-builder').hidden && !$('cc-builder').disabled && canAdd();
				for (const { item, control, number, key, count } of tiles) {
					const quantity = getQuantity(item.product_id);
					control.disabled = !enabled;
					control.dataset.added = quantity > 0 ? 'true' : 'false';
					count.textContent = quantity > 0 ? `×${quantity}` : '';
					control.setAttribute('aria-label', `Form item ${number}, ${item.name}${key ? `, key ${key}` : ''}${quantity > 0 ? `, ${quantity} in order` : ''}`);
				}
			}

			function showOrder(visible) {
				manager.hidden = visible;
				layout.hidden = !visible;
				context.hidden = !visible || !active;
				context.textContent = active?.name || '';
				navigation.hidden = !hasOrder;
				navigation.textContent = visible ? 'Order Patterns' : active ? 'Resume current form' : 'Resume current order';
				sync();
			}

			async function addItem(item, control) {
				if (control.disabled || !canAdd()) return;
				try {
					await onAdd(item, control);
				} catch (error) {
					status.textContent = error.message || 'This product could not be added.';
				}
				sync();
			}

			function flash(control) {
				if (!grid.contains(control)) return;
				control.querySelector('.cc-form-product-flash')?.remove();
				const feedback = el('span', { class: 'cc-form-product-flash', 'aria-hidden': 'true' });
				control.append(feedback);
				setTimeout(() => feedback.remove(), 600);
			}

			function renderGrid() {
				$('cc-form-products').hidden = !active;
				status.textContent = '';
				tiles = (active?.items || []).map((item, index) => {
					const number = Number(active.number_start) + index;
					const key = shortcut(number);
					const control = button('', () => addItem(item, control), 'button cc-form-product');
					const count = el('small', { class: 'cc-form-product-count', 'aria-hidden': 'true' });
					const text = el('span', { class: 'cc-form-product-text' });
					text.append(el('span', { class: 'cc-form-product-name' }, item.name), count);
					control.append(el('span', { class: 'cc-form-number', 'aria-hidden': 'true' }, number), text);
					if (key && key !== String(number)) control.append(el('kbd', { class: 'cc-form-key', 'aria-hidden': 'true' }, key));
					if (key) control.setAttribute('aria-keyshortcuts', key);
					return { item, control, number, key, count };
				});
				grid.replaceChildren(...tiles.map(({ control }) => control));
			}

			function renderList() {
				list.replaceChildren(...patterns.map((pattern) => {
					const row = el('article', { class: 'cc-form-pattern-row' });
					const details = el('div');
					const count = pattern.items.length;
					details.append(el('h3', {}, pattern.name), el('p', { class: 'cc-muted' }, `${orderTypes[pattern.order_type]} · ${fulfillmentTypes[pattern.fulfillment]} · ${count} ${count === 1 ? 'product' : 'products'}`));
					const actions = el('div', { class: 'cc-form-pattern-actions' });
					const edit = button('Edit', () => openEditor(pattern));
					edit.setAttribute('aria-label', `Edit ${pattern.name}`);
					edit.dataset.patternId = pattern.id;
					const start = button('Start order', () => { if (canSwitch()) onStart(pattern); }, 'button button-primary');
					start.setAttribute('aria-label', `Start order with ${pattern.name}`);
					start.dataset.startPatternId = pattern.id;
					actions.append(edit, start);
					row.append(details, actions);
					return row;
				}));
				if (!patterns.length) list.append(el('p', { class: 'cc-help' }, 'Create an order pattern for a paper form to get started.'));
			}

			function loadPatterns(retry = () => loadPatterns()) {
				if (listRequest) return listRequest;
				report('Loading order patterns…');
				list.setAttribute('aria-busy', 'true');
				newPattern.disabled = true;
				listRequest = api('order-patterns').then((result) => {
					if (!Array.isArray(result.patterns)) throw new Error('The order patterns could not be loaded.');
					patterns = result.patterns;
					renderList();
					report('');
					return true;
				}).catch((error) => {
					report(error.message || 'The order patterns could not be loaded.', 'error');
					$('cc-form-patterns-message').append(' ', button('Retry', retry));
					return false;
				}).finally(() => {
					list.removeAttribute('aria-busy');
					newPattern.disabled = false;
					listRequest = null;
				});
				return listRequest;
			}

			async function init(patternId, showExistingOrder = false) {
				const request = ++initialization;
				const loaded = await loadPatterns(() => init(patternId, showExistingOrder));
				if (request !== initialization) return null;
				active = patterns.find((pattern) => Number(pattern.id) === Number(patternId)) || null;
				hasOrder = Boolean(active || showExistingOrder);
				renderGrid();
				showOrder(hasOrder);
				if (active) onActivate?.(active, showExistingOrder);
				else if (patternId && loaded && !hasOrder) report('This order pattern is no longer available. Choose another pattern.', 'warning');
				sync();
				return active;
			}

			function openEditor(pattern) {
				if (listRequest || saving) return;
				editing = pattern || null;
				items = pattern ? [...pattern.items] : [];
				creationRequests.clear();
				nameField.value = pattern?.name || '';
				orderType.value = pattern?.order_type || 'regular';
				fulfillment.value = pattern?.fulfillment || 'pickup';
				numberStart.value = String(pattern?.number_start ?? 1);
				$('cc-form-pattern-editor-heading').textContent = pattern ? 'Edit Order Pattern' : 'New Order Pattern';
				search.value = '';
				queueSearch();
				report('');
				list.hidden = true;
				editor.hidden = false;
				reorderStatus.textContent = '';
				renderEditorItems();
				nameField.focus();
			}

			function closeEditor() {
				searchRequest?.abort();
				clearTimeout(searchTimer);
				clearPointerDrag();
				selectHandle(null);
				editor.hidden = true;
				list.hidden = false;
				editing = null;
				items = [];
				creationRequests.clear();
			}

			function renderEditorItems() {
				clearPointerDrag();
				selectHandle(null);
				const start = Number(numberStart.value);
				editorItems.replaceChildren(...items.map((item, index) => {
					const number = start + index;
					const key = shortcut(number);
					const row = el('div', { class: 'cc-form-pattern-item' });
					const details = el('div', { class: 'cc-form-pattern-item-name' });
					details.append(el('strong', {}, item.name), el('p', { class: 'cc-muted' }, key ? `Key ${key}` : 'Button only'));
					const actions = el('div', { class: 'cc-form-pattern-actions' });
					const handle = button('', (event) => activateHandle(index, event), 'button cc-form-drag-handle');
					handle.disabled = items.length < 2;
					handle.dataset.reorderIndex = index;
					handle.setAttribute('aria-label', `Reorder ${item.name}`);
					handle.setAttribute('aria-describedby', 'cc-form-reorder-help');
					handle.setAttribute('aria-keyshortcuts', 'ArrowUp ArrowDown');
					handle.setAttribute('aria-pressed', 'false');
					handle.append(el('span', { class: 'cc-form-drag-grip', 'aria-hidden': 'true' }));
					const remove = button('×', () => {
						items.splice(index, 1);
						renderEditorItems();
						(editorItems.children[Math.min(index, items.length - 1)]?.querySelector('[data-remove]') || search).focus();
					});
					remove.dataset.remove = '';
					remove.setAttribute('aria-label', `Remove ${item.name}`);
					actions.append(remove);
					row.append(handle, el('span', { class: 'cc-form-number' }, number), details, actions);
					return row;
				}));
				if (!items.length) editorItems.append(el('p', { class: 'cc-help' }, 'No products added yet.'));
			}

			function handleAt(index) {
				return editorItems.children[index]?.querySelector('.cc-form-drag-handle');
			}

			function selectHandle(index) {
				handleAt(selectedHandle)?.setAttribute('aria-pressed', 'false');
				selectedHandle = index;
				handleAt(index)?.setAttribute('aria-pressed', 'true');
			}

			function activateHandle(index, event) {
				if (!event.currentTarget.isConnected || (event.detail && lastDraggedHandle === event.currentTarget)) return;
				if (selectedHandle === null) {
					selectHandle(index);
					reorderStatus.textContent = `${items[index].name} selected. Choose another handle to move it there.`;
				} else if (selectedHandle === index) {
					selectHandle(null);
					reorderStatus.textContent = 'Reordering cancelled.';
				} else {
					moveItem(selectedHandle, index);
				}
			}

			function moveItem(from, to) {
				if (!items[to] || from === to) return;
				const [moved] = items.splice(from, 1);
				items.splice(to, 0, moved);
				renderEditorItems();
				handleAt(to)?.focus();
				reorderStatus.textContent = `${moved.name} moved to form item ${Number(numberStart.value) + to}.`;
			}

			function locateDropTarget(drag) {
				const rows = editorItems.children;
				const center = (row) => {
					const rect = row.getBoundingClientRect();
					return rect.top + rect.height / 2;
				};
				let to = drag.from;
				while (to > 0 && drag.y < center(rows[to - 1])) to--;
				while (to < rows.length - 1 && drag.y > center(rows[to + 1])) to++;
				if (to === drag.to) return;
				delete rows[drag.to].dataset.dropEdge;
				drag.to = to;
				if (to !== drag.from) rows[to].dataset.dropEdge = to < drag.from ? 'before' : 'after';
			}

			function scrollPointerDrag() {
				const drag = pointerDrag;
				drag.frame = 0;
				const edge = Math.min(64, window.innerHeight / 6);
				const distance = drag.y < edge ? -14 : drag.y > window.innerHeight - edge ? 14 : 0;
				if (!distance) return;
				const previous = window.scrollY;
				window.scrollBy({ top: distance, behavior: 'instant' });
				if (window.scrollY !== previous) {
					locateDropTarget(drag);
					drag.frame = window.requestAnimationFrame(scrollPointerDrag);
				}
			}

			function clearPointerDrag() {
				const drag = pointerDrag;
				if (!drag) return;
				pointerDrag = null;
				window.cancelAnimationFrame(drag.frame);
				delete editorItems.children[drag.from].dataset.dragging;
				delete editorItems.children[drag.to].dataset.dropEdge;
				if (drag.handle.hasPointerCapture(drag.pointerId)) drag.handle.releasePointerCapture(drag.pointerId);
			}

			function beginPointerDrag(event) {
				if (!event.isPrimary || event.button !== 0 || pointerDrag) return;
				const handle = event.target.closest('.cc-form-drag-handle:enabled');
				if (!handle) return;
				lastDraggedHandle = null;
				const index = Number(handle.dataset.reorderIndex);
				handle.setPointerCapture(event.pointerId);
				pointerDrag = { handle, pointerId: event.pointerId, from: index, to: index, startY: event.clientY, y: event.clientY, active: false, frame: 0 };
			}

			function updatePointerDrag(event) {
				const drag = pointerDrag;
				if (!drag || drag.pointerId !== event.pointerId) return;
				if (!drag.active) {
					if (Math.abs(event.clientY - drag.startY) < 5) return;
					drag.active = true;
					selectHandle(null);
					editorItems.children[drag.from].dataset.dragging = 'true';
				}
				drag.y = event.clientY;
				locateDropTarget(drag);
				if (!drag.frame) drag.frame = window.requestAnimationFrame(scrollPointerDrag);
			}

			function finishPointerDrag(event) {
				const drag = pointerDrag;
				if (!drag || drag.pointerId !== event.pointerId) return;
				if (drag.active) lastDraggedHandle = drag.handle;
				if (drag.active && event.type === 'pointerup') {
					drag.y = event.clientY;
					locateDropTarget(drag);
					clearPointerDrag();
					moveItem(drag.from, drag.to);
				} else clearPointerDrag();
			}

			function queueSearch() {
				searchRequest?.abort();
				clearTimeout(searchTimer);
				results.replaceChildren();
				results.hidden = true;
				const query = search.value.trim();
				searchStatus.textContent = query.length < 2 ? 'Enter at least two characters. Ticket products are excluded.' : 'Searching products…';
				if (query.length < 2) return;
				searchTimer = setTimeout(() => findProducts(query), 200);
			}

			async function findProducts(query) {
				const request = new AbortController();
				searchRequest = request;
				try {
					const { products = [] } = await searchCatalog(query, request.signal);
					if (request.signal.aborted || editor.hidden) return;
					for (const product of products) {
						const choice = button('', () => {
							if (items.length >= maxItems) { report(`An order pattern can contain up to ${maxItems} products.`, 'error'); return; }
							items.push({ product_id: product.id, name: product.name, sku: product.sku });
							renderEditorItems();
							report('');
							searchStatus.textContent = `${product.name} added to the pattern. ${items.length} ${items.length === 1 ? 'product' : 'products'}.`;
							search.focus();
						}, 'cc-search-result');
						const label = el('span');
						label.append(el('strong', {}, product.name));
						if (product.sku) label.append(el('small', {}, `SKU ${product.sku}`));
						choice.append(label, el('span', { 'aria-hidden': 'true' }, 'Add'));
						results.append(choice);
					}
					results.hidden = !products.length;
					searchStatus.textContent = products.length ? `${products.length} matching ${products.length === 1 ? 'product' : 'products'}.` : 'No products match this search.';
				} catch (error) {
					if (!request.signal.aborted) searchStatus.textContent = error.message || 'Products could not be loaded.';
				}
			}

			async function savePattern(event) {
				event.preventDefault();
				if (saving) return;
				if (!nameField.value.trim()) { report('Enter a pattern name.', 'error'); nameField.focus(); return; }
				if (!items.length) { report('Add a product to the order pattern.', 'error'); search.focus(); return; }
				clearPointerDrag();
				selectHandle(null);
				const input = { name: nameField.value.trim(), order_type: orderType.value, fulfillment: fulfillment.value, number_start: Number(numberStart.value), items: items.map(({ product_id }) => ({ product_id })) };
				if (editing) input.version = editing.version;
				else {
					const fingerprint = JSON.stringify(input);
					if (!creationRequests.has(fingerprint)) creationRequests.set(fingerprint, uid());
					input.request_id = creationRequests.get(fingerprint);
				}
				searchRequest?.abort();
				clearTimeout(searchTimer);
				const controls = [...editor.querySelectorAll('input:enabled, select:enabled, button:enabled')];
				controls.forEach((control) => { control.disabled = true; });
				saving = true;
				sync();
				report('Saving order pattern…');
				try {
					const { pattern } = await api(editing ? `order-patterns/${editing.id}` : 'order-patterns', input, undefined, editing ? 'PATCH' : 'POST');
					if (!pattern?.id) throw new Error('The save response did not include the order pattern. Try saving again.');
					patterns = [...patterns.filter(({ id }) => id !== pattern.id), pattern].sort((a, b) => a.name.localeCompare(b.name));
					renderList();
					closeEditor();
					list.querySelector(`[data-start-pattern-id="${Number(pattern.id)}"]`)?.focus();
					report('Order pattern saved.', 'success');
				} catch (error) {
					report(error.message || 'The order pattern could not be saved.', 'error');
				} finally {
					saving = false;
					controls.forEach((control) => { control.disabled = false; });
					sync();
					if (!editor.hidden) $('cc-form-save-pattern').focus();
				}
			}

			navigation.addEventListener('click', () => {
				if (saving) return;
				if (layout.hidden) {
					showOrder(true);
					($('cc-builder').hidden ? $('cc-payment-heading') : $('cc-customer-heading')).focus();
				} else if (canSwitch()) {
					showOrder(false);
					(editor.hidden ? $('cc-form-patterns-heading') : $('cc-form-pattern-editor-heading')).focus();
				}
			});
			newPattern.addEventListener('click', () => openEditor());
			$('cc-form-cancel-pattern').addEventListener('click', async () => {
				if (saving) return;
				const focusId = editing?.id;
				closeEditor();
				await loadPatterns();
				if (!manager.hidden && editor.hidden && document.activeElement === document.body) {
					(list.querySelector(`[data-pattern-id="${Number(focusId)}"]`) || newPattern).focus();
				}
			});
			editor.addEventListener('submit', savePattern);
			editorItems.addEventListener('pointerdown', beginPointerDrag);
			editorItems.addEventListener('pointermove', updatePointerDrag);
			['pointerup', 'pointercancel', 'lostpointercapture'].forEach((type) => editorItems.addEventListener(type, finishPointerDrag));
			editorItems.addEventListener('keydown', (event) => {
				const handle = event.target.closest('.cc-form-drag-handle');
				if (!handle || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
				if (event.key === 'Escape' && (pointerDrag || selectedHandle !== null)) {
					if (pointerDrag?.active) lastDraggedHandle = pointerDrag.handle;
					clearPointerDrag();
					selectHandle(null);
					reorderStatus.textContent = 'Reordering cancelled.';
					event.preventDefault();
				} else if (['ArrowUp', 'ArrowDown'].includes(event.key)) {
					event.preventDefault();
					const index = Number(handle.dataset.reorderIndex);
					moveItem(index, event.key === 'ArrowUp' ? index - 1 : index + 1);
				}
			});
			numberStart.addEventListener('change', renderEditorItems);
			search.addEventListener('input', queueSearch);
			search.addEventListener('keydown', (event) => {
				if (event.key === 'Enter' && !event.isComposing) { event.preventDefault(); results.querySelector('button:enabled')?.click(); }
			});
			document.addEventListener('keydown', (event) => {
				if (!active || layout.hidden || $('cc-builder').hidden || !$('cc-product-config').hidden || !canAdd() || document.querySelector('dialog[open]')) return;
				if (event.defaultPrevented || event.repeat || event.isComposing || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
				if (event.target.closest?.('input, textarea, select, [contenteditable]:not([contenteditable="false"])') || (document.activeElement !== document.body && !root.contains(document.activeElement))) return;
				const key = event.key.length === 1 ? event.key.toUpperCase() : '';
				const tile = key && tiles.find((entry) => entry.key === key && !entry.control.disabled);
				if (tile) { event.preventDefault(); addItem(tile.item, tile.control); }
			});

			return { init, sync, flash, activeId: () => active?.id || null };
		},
	};
})();
