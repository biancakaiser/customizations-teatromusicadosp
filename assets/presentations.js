/**
 * Progressive enhancement do shortcode [teatro_apresentacoes].
 *
 * A tabela já vem renderizada do servidor; este script substitui a navegação
 * (busca, filtros por coluna, agrupamento e paginação) por chamadas à rota REST
 * pública, sem recarregar a página. Cada filtro é um `<details>` com uma
 * `<input type="checkbox">` por valor — várias caixas marcadas na mesma coluna
 * filtram em OR (`col IN (...)`, resolvido no backend); nenhum campo dispara
 * busca sozinho, só o submit do formulário.
 *
 * Nem o modo plano nem o agrupado reimplementam a montagem da tabela em JS:
 * as duas rotas REST (`/presentations` e `/presentations/grouped`) devolvem
 * `{ html, total, ... }` com o `<table>` (ou a mensagem de "nada encontrado")
 * já pronto — `FlatTableRenderer`/`GroupedTableRenderer`/`ResultsContentRenderer`
 * no servidor. Este script só lê o estado do formulário, monta a URL da
 * requisição e troca o `innerHTML` do wrapper pelo HTML devolvido; paginação e
 * o texto de contagem continuam sendo pequenos templates aqui (não duplicam
 * formatação de dado, só interpolam números/links atrelados à URL atual).
 */
(function () {
	'use strict';

	var cfg = window.TeatroApresentacoes || {};
	var i18n = cfg.i18n || {};
	var groupIdSeq = 0;

	function ready(fn) {
		if (document.readyState !== 'loading') {
			fn();
		} else {
			document.addEventListener('DOMContentLoaded', fn);
		}
	}

	function escapeHtml(value) {
		return String(value).replace(/[&<>"']/g, function (chr) {
			return {
				'&': '&amp;',
				'<': '&lt;',
				'>': '&gt;',
				'"': '&quot;',
				"'": '&#39;'
			}[chr];
		});
	}

	// tap_f[<col>][]  ->  <col>  (um <input type="checkbox"> por valor)
	function filterColumnName(checkboxName) {
		var match = /^tap_f\[(.+)\]\[\]$/.exec(checkboxName || '');
		return match ? match[1] : '';
	}

	// Comparação sem acento e sem caixa, para a busca interna dos filtros longos.
	var DIACRITICS = /[̀-ͯ]/g;
	function normalizeText(value) {
		var str = String(value == null ? '' : value);
		str = str.normalize ? str.normalize('NFD').replace(DIACRITICS, '') : str;
		return str.toLowerCase();
	}

	/**
	 * Cada filtro já é uma "caixa tipo select" nativa (`<details>` com uma
	 * `<input type="checkbox">` por valor — abre/fecha e marca/desmarca sem
	 * JS). Aqui só ligamos dois acabamentos que dependem de JS:
	 *  - nos filtros `--searchable`, o campo de busca filtra (mostra/esconde)
	 *    as linhas da lista — NÃO dispara busca na tabela;
	 *  - o contador ao lado do rótulo reflete quantas caixas estão marcadas.
	 * Nenhum dos dois altera o valor que vai no submit — só a apresentação.
	 */
	function enhanceFilterField(fieldEl) {
		var search = fieldEl.id ? document.getElementById(fieldEl.id + '-search') : null;
		var rows = fieldEl.querySelectorAll('.teatro-apresentacoes__filter-option');
		var countEl = fieldEl.id ? document.getElementById(fieldEl.id + '-count') : null;
		var boxes = fieldEl.querySelectorAll('input[type="checkbox"]');

		if (search) {
			search.addEventListener('input', function () {
				var q = normalizeText(search.value);
				Array.prototype.forEach.call(rows, function (row) {
					row.hidden = q !== '' && normalizeText(row.textContent).indexOf(q) === -1;
				});
			});
			// Enter no campo de busca não deve submeter o formulário inteiro.
			search.addEventListener('keydown', function (event) {
				if (event.key === 'Enter') {
					event.preventDefault();
				}
			});
		}

		if (countEl) {
			var updateCount = function () {
				var n = fieldEl.querySelectorAll('input[type="checkbox"]:checked').length;
				countEl.textContent = String(n);
				countEl.hidden = n === 0;
			};
			Array.prototype.forEach.call(boxes, function (box) {
				box.addEventListener('change', updateCount);
			});
		}

		// Esc fecha o painel e devolve o foco ao rótulo (o <details> nativo não
		// faz isso sozinho).
		fieldEl.addEventListener('keydown', function (event) {
			if (event.key === 'Escape' && fieldEl.open) {
				fieldEl.open = false;
				var summary = fieldEl.querySelector('summary');
				if (summary) {
					summary.focus();
				}
			}
		});
	}

	// Clicar fora de um filtro aberto fecha o painel (o <details> nativo, sem
	// isso, só fecha reclicando no próprio <summary>).
	function closeFilterFieldsOutside(root) {
		document.addEventListener('click', function (event) {
			var open = root.querySelectorAll('details.teatro-apresentacoes__filter-field[open]');
			Array.prototype.forEach.call(open, function (det) {
				if (!det.contains(event.target)) {
					det.open = false;
				}
			});
		});
	}

	// Faixa do grupo (`.teatro-apresentacoes__group-row`) vira um disclosure:
	// injeta um <button> real dentro do <th> (move o texto existente para
	// dentro, sem alterá-lo) e fecha o grupo por padrão. O <th> mantém
	// scope/colspan intactos — só ganha um filho interativo. Feito 100% em JS
	// para preservar a garantia de "funciona sem JS": sem JS, a classe
	// `is-collapsed` nunca existe e nenhuma linha some.
	function setupGroupAccordion(container) {
		var rows = container.querySelectorAll('.teatro-apresentacoes__group-row');
		Array.prototype.forEach.call(rows, function (row) {
			var th = row.querySelector('th');
			var tbody = row.parentNode;
			if (!th || !tbody || th.querySelector('.teatro-apresentacoes__group-toggle')) {
				return;
			}

			// Só o rótulo (`__group-label`) vai para o botão; o link "Ver Item"
			// (`__group-link`) fica como irmão dele — <a> dentro de <button> é
			// inválido. Sem o rótulo (HTML antigo), usa o <th> inteiro.
			var label = th.querySelector('.teatro-apresentacoes__group-label');

			var button = document.createElement('button');
			button.type = 'button';
			button.className = 'teatro-apresentacoes__group-toggle';
			button.innerHTML = label ? label.innerHTML : th.innerHTML;
			button.setAttribute('aria-expanded', 'false');

			if (!tbody.id) {
				groupIdSeq += 1;
				tbody.id = 'teatro-apresentacoes-group-' + groupIdSeq;
			}
			button.setAttribute('aria-controls', tbody.id);

			if (label) {
				label.parentNode.replaceChild(button, label);
			} else {
				th.innerHTML = '';
				th.appendChild(button);
			}

			tbody.classList.add('is-collapsed');
		});
	}

	// Botão "Expandir todos / Recolher todos": vai no slot
	// `.teatro-apresentacoes__group-actions` renderizado pelo PHP ao lado do
	// contador (fora do wrapper da tabela, cujo `innerHTML` é trocado a cada
	// busca). O slot é sempre esvaziado antes, então o botão nunca duplica e
	// some no modo plano/sem resultados. Só existe com JS (sem JS nenhum
	// grupo colapsa, então não há o que alternar).
	function setupToggleAll(root) {
		var slot = root.querySelector('.teatro-apresentacoes__group-actions');
		if (!slot) {
			return;
		}
		slot.innerHTML = '';

		var groups = root.querySelectorAll('tbody.teatro-apresentacoes__group');
		if (!groups.length) {
			return;
		}

		var ids = Array.prototype.map.call(groups, function (tbody) {
			return tbody.id;
		});

		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'teatro-apresentacoes__group-toggle-all';
		button.setAttribute('aria-controls', ids.join(' '));

		slot.appendChild(button);

		syncToggleAll(root);
	}

	// Rótulo/estado do botão global refletem o estado real dos grupos: se
	// algum está fechado, a ação é "Expandir todos"; senão, "Recolher todos".
	function syncToggleAll(container) {
		var button = container.querySelector('.teatro-apresentacoes__group-toggle-all');
		if (!button) {
			return;
		}
		var anyCollapsed = !!container.querySelector('tbody.teatro-apresentacoes__group.is-collapsed');
		button.setAttribute('aria-expanded', anyCollapsed ? 'false' : 'true');
		button.textContent = anyCollapsed ?
			(i18n.expandAll || 'Expandir todos') :
			(i18n.collapseAll || 'Recolher todos');
	}

	function setGroupCollapsed(tbody, collapsed) {
		tbody.classList.toggle('is-collapsed', collapsed);
		var toggle = tbody.querySelector('.teatro-apresentacoes__group-toggle');
		if (toggle) {
			toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
		}
	}

	function enhance(root) {
		var rest = root.getAttribute('data-rest');
		if (!rest || typeof window.fetch !== 'function') {
			return;
		}

		var DEFAULT_ORDERBY = 'presentationDate';
		var DEFAULT_RESULTS_PER_PAGE = 100;

		// Opções de "Ordenado por:" por modo de agrupamento ('' = modo plano),
		// para repopular o <select> quando o agrupamento muda sem recarregar.
		var sortColumns = {};
		try {
			sortColumns = JSON.parse(root.getAttribute('data-sort-columns') || '{}');
		} catch (e) {
			sortColumns = {};
		}

		var form = root.querySelector('#teatro-apresentacoes-form');
		var searchInput = root.querySelector('#teatro-apresentacoes-s');
		var groupSelect = root.querySelector('#teatro-apresentacoes-group');
		var orderbySelect = root.querySelector('#teatro-apresentacoes-orderby');
		var orderSelect = root.querySelector('#teatro-apresentacoes-order');
		var sortField = root.querySelector('.teatro-apresentacoes__sort-field');
		var dateFromInput = root.querySelector('#teatro-apresentacoes-date-from');
		var dateToInput = root.querySelector('#teatro-apresentacoes-date-to');
		var clearButton = root.querySelector('#teatro-apresentacoes-clear-button');
		var resultsPerPageSelect = root.querySelector('#teatro-apresentacoes-results-per-page');
		var wrap = root.querySelector('#teatro-apresentacoes-table-wrap');
		var countEl = root.querySelector('#teatro-apresentacoes-count');
		var groupCountEl = root.querySelector('#teatro-apresentacoes-group-count');
		var sessionsCountEl = root.querySelector('#teatro-apresentacoes-sessions-count');
		if (!wrap) {
			return;
		}

		setupGroupAccordion(wrap);
		setupToggleAll(root);

		// Formulário de submit único: nenhum campo é listener de ação imediata.
		// O estado só é lido (readFields) e a tabela só recarrega no submit.
		var state = {
			page: 1,
			submitted: root.getAttribute('data-submitted') === '1',
			search: '',
			group: '',
			orderby: DEFAULT_ORDERBY,
			order: 'ASC',
			filters: {},
			dateFrom: '',
			dateTo: '',
			resultsPerPage: DEFAULT_RESULTS_PER_PAGE
		};

		// Lê todos os campos do formulário para o `state` (chamado no submit e uma
		// vez no início, para refletir o que o servidor já renderizou como `selected`).
		function readFields() {
			state.search = searchInput ? searchInput.value.trim() : '';
			state.group = groupSelect ? groupSelect.value : '';
			// A ordenação só existe no modo agrupado; no plano vale o padrão.
			if (state.group) {
				state.orderby = orderbySelect ? orderbySelect.value : DEFAULT_ORDERBY;
				state.order = (orderSelect ? orderSelect.value : 'ASC').toUpperCase() === 'DESC' ? 'DESC' : 'ASC';
			} else {
				state.orderby = DEFAULT_ORDERBY;
				state.order = 'ASC';
			}
			state.dateFrom = dateFromInput ? dateFromInput.value.trim() : '';
			state.dateTo = dateToInput ? dateToInput.value.trim() : '';
			state.resultsPerPage = resultsPerPageSelect ? (parseInt(resultsPerPageSelect.value, 10) || 0) : DEFAULT_RESULTS_PER_PAGE;
			state.filters = {};
			var checked = root.querySelectorAll('input[type="checkbox"][name^="tap_f["]:checked');
			Array.prototype.forEach.call(checked, function (box) {
				var col = filterColumnName(box.name);
				if (!col) {
					return;
				}
				if (!state.filters[col]) {
					state.filters[col] = [];
				}
				state.filters[col].push(box.value);
			});
		}
		readFields();

		// O ordenador só aparece (e só é enviado) com algum agrupamento ativo.
		function toggleSortField() {
			var active = !!state.group;
			if (sortField) {
				sortField.hidden = !active;
			}
			if (orderbySelect) {
				orderbySelect.disabled = !active;
			}
			if (orderSelect) {
				orderSelect.disabled = !active;
			}
		}

		// "Sem Paginação" só existe no modo agrupado: sem agrupamento a opção fica
		// escondida/desativada e, se estava escolhida, volta ao tamanho padrão
		// (a tabela plana inteira estoura a memória do PHP no servidor).
		function syncPageSizeOptions() {
			if (!resultsPerPageSelect) {
				return;
			}
			var active = !!state.group;
			var groupedOnly = resultsPerPageSelect.querySelectorAll('option[data-grouped-only]');
			Array.prototype.forEach.call(groupedOnly, function (opt) {
				opt.disabled = !active;
				opt.hidden = !active;
			});
			if (!active && state.resultsPerPage === 0) {
				state.resultsPerPage = DEFAULT_RESULTS_PER_PAGE;
				resultsPerPageSelect.value = String(DEFAULT_RESULTS_PER_PAGE);
			}
		}

		// Ao trocar o agrupamento, as colunas ordenáveis mudam: repopula o
		// <select> "Ordenado por:" a partir de data-sort-columns e descarta uma
		// seleção que não exista no novo modo. Sem agrupamento, esconde o campo e
		// volta à ordem padrão. Só mexe no formulário — não busca.
		function syncOrderbyOptions() {
			toggleSortField();
			syncPageSizeOptions();
			if (!state.group) {
				state.orderby = DEFAULT_ORDERBY;
				state.order = 'ASC';
				return;
			}
			if (!orderbySelect) {
				return;
			}
			var opts = sortColumns[state.group] || {};
			var keys = Object.keys(opts);
			if (!keys.length) {
				return;
			}
			if (keys.indexOf(state.orderby) === -1) {
				state.orderby = keys[0];
			}
			orderbySelect.innerHTML = '';
			keys.forEach(function (key) {
				var opt = document.createElement('option');
				opt.value = key;
				opt.textContent = opts[key];
				if (key === state.orderby) {
					opt.selected = true;
				}
				orderbySelect.appendChild(opt);
			});
		}

		// Mantém as <option> de "Ordenado por:" coerentes com o agrupamento
		// escolhido (troca visual apenas, sem consultar a tabela).
		if (groupSelect) {
			groupSelect.addEventListener('change', function () {
				state.group = groupSelect.value;
				syncOrderbyOptions();
			});
		}

		// Acabamentos de JS nos filtros (busca interna + contador); o
		// funcionamento base (abrir/marcar/desmarcar) já é nativo do <details>.
		Array.prototype.forEach.call(
			root.querySelectorAll('.teatro-apresentacoes__filter-field'),
			enhanceFilterField
		);
		closeFilterFieldsOutside(root);

		function requestHeaders() {
			var headers = { Accept: 'application/json' };
			if (cfg.nonce) {
				headers['X-WP-Nonce'] = cfg.nonce;
			}
			return headers;
		}

		// Vários valores por coluna são combinados em OR pelo backend
		// (`col IN (...)`) — cada um vira sua própria entrada `filters[col][]`.
		// O intervalo de datas (`date_from`/`date_to`) é um `>=`/`<=` sobre
		// presentationDate, resolvido no mesmo backend (PresentationFilterClause).
		function applyFilterParams(url) {
			Object.keys(state.filters).forEach(function (col) {
				(state.filters[col] || []).forEach(function (value) {
					if (value !== null && value !== undefined && value !== '') {
						url.searchParams.append('filters[' + col + '][]', value);
					}
				});
			});
			if (state.dateFrom) {
				url.searchParams.set('date_from', state.dateFrom);
			}
			if (state.dateTo) {
				url.searchParams.set('date_to', state.dateTo);
			}
		}

		function buildUrl() {
			var url = new URL(rest, window.location.origin);
			url.searchParams.set('page', state.page);
			// Tabela plana é sempre paginada (0 = "Sem Paginação" só no agrupado).
			url.searchParams.set('per_page', state.resultsPerPage || DEFAULT_RESULTS_PER_PAGE);
			// Tabela plana: sem ordenação escolhível, o REST usa o padrão.
			if (state.search) {
				url.searchParams.set('search', state.search);
			}
			applyFilterParams(url);
			return url.toString();
		}

		function setBusy(busy) {
			if (busy) {
				wrap.setAttribute('aria-busy', 'true');
				wrap.setAttribute('data-loading-text', i18n.loading || '');
			} else {
				wrap.removeAttribute('aria-busy');
			}
		}

		function goTo(page) {
			state.page = Math.max(1, page);
			load();
		}

		function renderPagination(totalPages) {
			var nav = root.querySelector('#teatro-apresentacoes-pagination');

			if (totalPages <= 1) {
				if (nav) {
					nav.parentNode.removeChild(nav);
				}
				return;
			}

			if (!nav) {
				nav = document.createElement('nav');
				nav.id = 'teatro-apresentacoes-pagination';
				nav.className = 'teatro-apresentacoes__pagination';
				nav.setAttribute('aria-label', 'Paginação');
				// A nav some do DOM quando totalPages<=1 (acima) — se ela precisa
				// reaparecer, tem que voltar dentro da mesma barra que já tem o
				// seletor "Resultados por página" (renderizada pelo servidor desde
				// o 1º submit), não solta como filha direta de `root`.
				var bar = root.querySelector('.teatro-apresentacoes__pagination-bar');
				if (bar) {
					bar.insertBefore(nav, bar.firstChild);
				} else {
					root.appendChild(nav);
				}
			}
			nav.innerHTML = '';

			function addItem(label, page, extraClass, disabled) {
				var node;
				if (disabled) {
					node = document.createElement('span');
				} else {
					node = document.createElement('a');
					node.href = '#';
					node.addEventListener('click', function (event) {
						event.preventDefault();
						goTo(page);
					});
				}
				node.className = 'page-numbers' +
					(extraClass ? ' ' + extraClass : '') +
					(page === state.page && !extraClass ? ' current' : '');
				node.innerHTML = label;
				nav.appendChild(node);
			}

			function addDots() {
				var dots = document.createElement('span');
				dots.className = 'page-numbers dots';
				dots.textContent = '…';
				nav.appendChild(dots);
			}

			addItem(i18n.prev || '&laquo;', state.page - 1, 'prev', state.page <= 1);

			var start = Math.max(1, state.page - 2);
			var end = Math.min(totalPages, state.page + 2);
			if (start > 1) {
				addItem('1', 1);
			}
			if (start > 2) {
				addDots();
			}
			for (var page = start; page <= end; page++) {
				addItem(String(page), page, page === state.page ? 'current' : '');
			}
			if (end < totalPages - 1) {
				addDots();
			}
			if (end < totalPages) {
				addItem(String(totalPages), totalPages);
			}

			addItem(i18n.next || '&raquo;', state.page + 1, 'next', state.page >= totalPages);
		}

		function syncHistory() {
			if (!window.history || !window.history.replaceState) {
				return;
			}
			var url = new URL(window.location.href);
			// tap_go é o marcador de "já houve submit" que o servidor lê para
			// decidir se renderiza a tabela.
			if (state.submitted) {
				url.searchParams.set('tap_go', '1');
			} else {
				url.searchParams.delete('tap_go');
			}
			if (state.search) {
				url.searchParams.set('tap_s', state.search);
			} else {
				url.searchParams.delete('tap_s');
			}
			if (state.page > 1) {
				url.searchParams.set('tap_paged', String(state.page));
			} else {
				url.searchParams.delete('tap_paged');
			}
			if (state.group) {
				url.searchParams.set('tap_group', state.group);
			} else {
				url.searchParams.delete('tap_group');
			}
			if (state.resultsPerPage !== DEFAULT_RESULTS_PER_PAGE) {
				url.searchParams.set('tap_rpp', String(state.resultsPerPage));
			} else {
				url.searchParams.delete('tap_rpp');
			}
			if (state.group && state.orderby && state.orderby !== DEFAULT_ORDERBY) {
				url.searchParams.set('tap_orderby', state.orderby);
			} else {
				url.searchParams.delete('tap_orderby');
			}
			if (state.group && state.order === 'DESC') {
				url.searchParams.set('tap_order', 'DESC');
			} else {
				url.searchParams.delete('tap_order');
			}
			if (state.dateFrom) {
				url.searchParams.set('tap_from', state.dateFrom);
			} else {
				url.searchParams.delete('tap_from');
			}
			if (state.dateTo) {
				url.searchParams.set('tap_to', state.dateTo);
			} else {
				url.searchParams.delete('tap_to');
			}
			var staleFilterKeys = [];
			url.searchParams.forEach(function (value, key) {
				if (key.indexOf('tap_f[') === 0) {
					staleFilterKeys.push(key);
				}
			});
			staleFilterKeys.forEach(function (key) {
				url.searchParams.delete(key);
			});
			Object.keys(state.filters).forEach(function (col) {
				(state.filters[col] || []).forEach(function (value) {
					if (value) {
						url.searchParams.append('tap_f[' + col + '][]', value);
					}
				});
			});
			window.history.replaceState({}, '', url.toString());
		}

		// "N espetáculo(s)" ou "N representação(ões)": singular só para 1.
		function formatCount(n, one, many) {
			var template = (n === 1 && one) ? one : many;
			return template.replace('%s', n.toLocaleString());
		}

		// Contadores da barra de resultados, nos dois modos: nº de espetáculos
		// (`total`) e soma de representações (`sessions`) do resultado filtrado inteiro.
		function updateCounts(payload) {
			if (countEl && i18n.results) {
				countEl.hidden = false;
				countEl.textContent = formatCount(payload.total || 0, i18n.resultsOne, i18n.results);
			}
			if (sessionsCountEl && i18n.sessions) {
				sessionsCountEl.hidden = false;
				sessionsCountEl.textContent = formatCount(payload.sessions || 0, i18n.sessionsOne, i18n.sessions);
			}
		}

		// Agrupamento ativo: o servidor monta a árvore e devolve o HTML da
		// tabela pronto (`{ html, total, sessions, group_count_text, total_pages }`); aqui só
		// trocamos o innerHTML do wrapper (a paginação some).
		function loadGrouped() {
			setBusy(true);
			wrap.classList.add('teatro-apresentacoes__table-wrap--grouped');

			var url = new URL(rest + '/grouped', window.location.origin);
			url.searchParams.set('group', state.group);
			url.searchParams.set('page', state.page);
			url.searchParams.set('per_page', state.resultsPerPage);
			url.searchParams.set('orderby', state.orderby);
			url.searchParams.set('order', state.order);
			if (state.search) {
				url.searchParams.set('search', state.search);
			}
			applyFilterParams(url);

			window.fetch(url.toString(), { headers: requestHeaders(), credentials: 'same-origin' })
				.then(function (response) {
					if (!response.ok) {
						throw new Error('HTTP ' + response.status);
					}
					return response.json();
				})
				.then(function (payload) {
					wrap.innerHTML = payload.html;
					setupGroupAccordion(wrap);
					setupToggleAll(root);
					renderPagination(payload.total_pages);
					updateCounts(payload);
					// Nº de itens do agrupamento, já formatado pelo servidor ("12 companhias").
					if (groupCountEl) {
						groupCountEl.textContent = payload.group_count_text || '';
						groupCountEl.hidden = !payload.group_count_text;
					}
					syncHistory();
				})
				.catch(function () {
					wrap.innerHTML = '<p class="teatro-apresentacoes__empty">' +
						escapeHtml(i18n.error || '') + '</p>';
					setupToggleAll(root);
				})
				.then(function () {
					setBusy(false);
				});
		}

		function load() {
			if (state.group) {
				loadGrouped();
				return;
			}

			wrap.classList.remove('teatro-apresentacoes__table-wrap--grouped');
			setBusy(true);

			window.fetch(buildUrl(), { headers: requestHeaders(), credentials: 'same-origin' })
				.then(function (response) {
					if (!response.ok) {
						throw new Error('HTTP ' + response.status);
					}
					return response.json();
				})
				.then(function (payload) {
					wrap.innerHTML = payload.html;
					setupToggleAll(root);
					renderPagination(payload.total_pages);
					updateCounts(payload);
					if (groupCountEl) {
						groupCountEl.hidden = true;
					}
					syncHistory();
				})
				.catch(function () {
					wrap.innerHTML = '<p class="teatro-apresentacoes__empty">' +
						escapeHtml(i18n.error || '') + '</p>';
					setupToggleAll(root);
				})
				.then(function () {
					setBusy(false);
				});
		}

		// Único ponto de disparo de busca: o submit do formulário.
		if (form) {
			form.addEventListener('submit', function (event) {
				event.preventDefault();
				readFields();
				syncOrderbyOptions();
				state.submitted = true;
				state.page = 1;
				load();
			});
		}

		// "Limpar Filtros": zera todos os campos do formulário (busca, datas,
		// agrupamento, ordenação e caixas de filtro) e refaz a busca, como um
		// submit — não é `type="reset"` porque isso devolveria os campos ao
		// estado renderizado pelo servidor (ex.: filtros vindos da URL), não a
		// um estado vazio.
		if (clearButton) {
			clearButton.addEventListener('click', function () {
				if (searchInput) {
					searchInput.value = '';
				}
				if (dateFromInput) {
					dateFromInput.value = '';
				}
				if (dateToInput) {
					dateToInput.value = '';
				}
				if (groupSelect) {
					groupSelect.value = '';
				}
				if (orderSelect) {
					orderSelect.value = 'ASC';
				}

				var checked = root.querySelectorAll('input[type="checkbox"][name^="tap_f["]');
				Array.prototype.forEach.call(checked, function (box) {
					box.checked = false;
				});
				var counts = root.querySelectorAll('.teatro-apresentacoes__filter-count');
				Array.prototype.forEach.call(counts, function (countEl) {
					countEl.textContent = '0';
					countEl.hidden = true;
				});
				var searchBoxes = root.querySelectorAll('.teatro-apresentacoes__filter-search');
				Array.prototype.forEach.call(searchBoxes, function (input) {
					input.value = '';
				});
				var optionRows = root.querySelectorAll('.teatro-apresentacoes__filter-option');
				Array.prototype.forEach.call(optionRows, function (row) {
					row.hidden = false;
				});

				readFields();
				syncOrderbyOptions();
				state.submitted = true;
				state.page = 1;
				load();
			});
		}

		// Seletor "Resultados por página" (existe nos dois modos; "Sem Paginação"
		// só no agrupado, ver syncPageSizeOptions): trocar o
		// valor recarrega na hora, como um clique de paginação — não é um campo
		// de filtro, é navegação, então não precisa esperar o submit do form.
		if (resultsPerPageSelect) {
			resultsPerPageSelect.addEventListener('change', function () {
				state.resultsPerPage = parseInt(resultsPerPageSelect.value, 10) || 0;
				state.page = 1;
				state.submitted = true;
				load();
			});
		}

		// Intercepta os links de paginação renderizados pelo servidor.
		root.addEventListener('click', function (event) {
			var target = event.target;
			var link = target && target.closest ?
				target.closest('#teatro-apresentacoes-pagination a') : null;
			if (!link) {
				return;
			}
			var match = /[?&]tap_paged=(\d+)/.exec(link.getAttribute('href') || '');
			if (!match) {
				return;
			}
			event.preventDefault();
			goTo(parseInt(match[1], 10));
		});

		// Clique no botão injetado por setupGroupAccordion alterna a
		// visibilidade das linhas do grupo (CSS cuida via `.is-collapsed`).
		// Não há listener de teclado separado: é um <button> nativo, então
		// Enter/Espaço já funcionam sem código extra.
		root.addEventListener('click', function (event) {
			var target = event.target && event.target.closest ? event.target : null;
			if (!target) {
				return;
			}

			// Botão global: expande tudo se algum grupo está fechado; senão
			// recolhe tudo.
			if (target.closest('.teatro-apresentacoes__group-toggle-all')) {
				var groups = wrap.querySelectorAll('tbody.teatro-apresentacoes__group');
				var expand = !!wrap.querySelector('tbody.teatro-apresentacoes__group.is-collapsed');
				Array.prototype.forEach.call(groups, function (tbody) {
					setGroupCollapsed(tbody, !expand);
				});
				syncToggleAll(root);
				return;
			}

			var button = target.closest('.teatro-apresentacoes__group-toggle');
			if (!button) {
				return;
			}
			var tbody = button.closest('tbody.teatro-apresentacoes__group');
			if (!tbody) {
				return;
			}
			setGroupCollapsed(tbody, !tbody.classList.contains('is-collapsed'));
			syncToggleAll(root);
		});
	}

	ready(function () {
		var roots = document.querySelectorAll('.teatro-apresentacoes');
		Array.prototype.forEach.call(roots, enhance);
	});
})();
