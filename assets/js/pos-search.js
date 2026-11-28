const filterForm = document.querySelector('#pos-search');
const catalog = document.querySelector('#pos-catalog');
const searchStatus = document.querySelector('#pos-search-status');
const searchInput = filterForm.elements.q;
const orderTypeLinks = Array.from(document.querySelectorAll('#pos-order-types [data-order-type]'));
let searchTimer;
let pendingSearch;
let resultsReady = true;

async function refreshProducts() {
  const request = new AbortController();
  pendingSearch = request;
  const url = new URL(filterForm.action);
  url.search = new URLSearchParams(new FormData(filterForm)).toString();

  try {
    const response = await fetch(url, { signal: request.signal });
    if (!response.ok) throw new Error('Could not load products');

    const page = new DOMParser().parseFromString(await response.text(), 'text/html');
    if (request.signal.aborted) return;

    const nextCatalog = page.querySelector('#pos-catalog');
    if (!nextCatalog) {
      window.location.assign(response.url);
      return;
    }

    catalog.replaceChildren(...nextCatalog.childNodes);
    resultsReady = true;
    history.replaceState(history.state, '', url);
    searchStatus.textContent = catalog.querySelector('#pos-catalog-toolbar > span').textContent;
    searchStatus.classList.add('visually-hidden');
  } catch (error) {
    if (request.signal.aborted) return;
    searchStatus.classList.remove('visually-hidden');
    searchStatus.textContent = searchStatus.dataset.error;
  } finally {
    if (!request.signal.aborted) catalog.removeAttribute('aria-busy');
  }
}

function queueSearch(delay) {
  clearTimeout(searchTimer);
  pendingSearch?.abort();
  resultsReady = false;
  catalog.setAttribute('aria-busy', 'true');
  searchTimer = setTimeout(refreshProducts, delay);
}

searchInput.addEventListener('input', () => queueSearch(180));
filterForm.elements.cat.addEventListener('change', () => queueSearch(0));
filterForm.addEventListener('submit', (event) => {
  event.preventDefault();
  const products = catalog.querySelectorAll('.menu-tile');
  if (resultsReady && searchInput.value.trim() && products.length === 1) {
    products[0].click();
    return;
  }
  queueSearch(0);
});

for (const link of orderTypeLinks) {
  link.addEventListener('click', (event) => {
    if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
    event.preventDefault();
    const params = new URLSearchParams(new FormData(filterForm));
    params.set('order_type', link.dataset.orderType);
    const url = new URL(filterForm.action);
    url.search = params.toString();
    window.location.assign(url);
  });
}

const shortcutTargets = {
  F2: '#pos-search input[name="q"]',
  F3: '#pos-order-types [aria-current="true"]',
  F4: '#pos-catalog .menu-tile',
  F7: '.pos-cart-scroll .qty-btn',
  F9: '#pos-save-order',
};

document.addEventListener('keydown', (event) => {
  if (event.defaultPrevented || event.isComposing || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;

  const typeIndex = orderTypeLinks.indexOf(event.target);
  if (typeIndex >= 0 && (event.key === 'ArrowLeft' || event.key === 'ArrowRight')) {
    event.preventDefault();
    const right = document.documentElement.dir === 'rtl' ? -1 : 1;
    const step = event.key === 'ArrowLeft' ? -right : right;
    orderTypeLinks[(typeIndex + step + orderTypeLinks.length) % orderTypeLinks.length].focus();
    return;
  }

  const fromSearch = event.target === searchInput;
  const fromProduct = catalog.contains(event.target) && event.target.matches('.menu-tile');
  if (event.key === 'Escape' && ((fromSearch && searchInput.value) || fromProduct)) {
    event.preventDefault();
    searchInput.focus();
    if (fromSearch) {
      searchInput.value = '';
      queueSearch(0);
    }
    return;
  }

  if ((fromSearch || fromProduct) && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
    const products = resultsReady ? Array.from(catalog.querySelectorAll('.menu-tile')) : [];
    if (!products.length) return;

    event.preventDefault();
    const index = products.indexOf(event.target);
    const next = event.key === 'ArrowDown' ? index + 1 : index - 1;
    if (next < 0 && fromProduct) {
      searchInput.focus();
    } else {
      products[next < 0 ? products.length - 1 : Math.min(next, products.length - 1)].focus();
    }
    return;
  }

  const selector = shortcutTargets[event.key];
  if (!selector || (event.key === 'F4' && !resultsReady)) return;

  const target = document.querySelector(selector);
  if (!target || target.disabled) return;

  event.preventDefault();
  target.focus();
  if (event.key === 'F2') target.select();
});
