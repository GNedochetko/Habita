'use strict';
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('[data-confirm-delete]').forEach(button => button.addEventListener('click', event => {
    if (!window.confirm('Excluir este imóvel? Esta ação remove o anúncio.')) event.preventDefault();
  }));
  const toggle = document.querySelector('.h-menu-toggle');
  const sidebar = document.getElementById('habita-navigation');
  const mobile = window.matchMedia('(max-width: 760px)');
  const syncMenu = () => {
    const closed = mobile.matches && !document.body.classList.contains('h-menu-open');
    if (sidebar) { sidebar.inert = closed; sidebar.setAttribute('aria-hidden', String(closed)); }
  };
  const close = () => {
    const wasOpen = document.body.classList.contains('h-menu-open');
    document.body.classList.remove('h-menu-open'); toggle?.setAttribute('aria-expanded', 'false'); syncMenu();
    if (wasOpen && mobile.matches) toggle?.focus();
  };
  toggle?.addEventListener('click', () => {
    const open = document.body.classList.toggle('h-menu-open');
    toggle.setAttribute('aria-expanded', String(open)); syncMenu();
    if (open) sidebar?.querySelector('a')?.focus();
  });
  document.querySelector('[data-close-menu]')?.addEventListener('click', close);
  document.addEventListener('keydown', e => { if (e.key === 'Escape') close(); });
  mobile.addEventListener('change', () => { if (!mobile.matches) close(); syncMenu(); });
  syncMenu();
  document.querySelectorAll('[data-toggle-password]').forEach(button => button.addEventListener('click', () => {
    const input = document.getElementById(button.dataset.togglePassword || 'password');
    if (!input) return;
    const visible = input.type === 'password';
    input.type = visible ? 'text' : 'password';
    button.textContent = visible ? 'Ocultar' : 'Mostrar';
    button.setAttribute('aria-label', visible ? 'Ocultar senha' : 'Mostrar senha');
    button.setAttribute('aria-pressed', String(visible));
  }));
  // Stable enum codes stay in form values; translate table cells and status text only.
  const labels = {...window.HabitaComponentLabels,Applicant:'Interessado',Tenant:'Inquilino','Previous tenant':'Ex-inquilino',Application:'Proposta',Lease:'Contrato','Historical lease':'Encerrado',Occupied:'Ocupado',Listed:'Disponível',Unlisted:'Indisponível',Fixed:'Prazo determinado','Fixed with rollover':'Prazo com renovação','At-will':'Prazo indeterminado',Monthly:'Mensal',Daily:'Diária',Weekly:'Semanal','Every two weeks':'Quinzenal','Every two months':'Bimestral',Quarterly:'Trimestral','Every six months':'Semestral',Yearly:'Anual','One time':'Parcela única','Single family':'Casa','Multi family':'Residencial',Commercial:'Comercial',Other:'Outro'};
  const enumFields = ['status','type','country','recurring_charges_frequency','operating_account'];
  const labelSelector = enumFields.flatMap(field => [
    `td[class*="-${field}"]`, `td[class*="-${field}"] a`, `select[name="${field}"] option`,
    `[id^="s2id_${field}"] .select2-chosen`, `[data-filter-field="${field}"] option`,
    `[data-filter-field="${field}"] .select2-chosen`
  ]).concat(['.radio label','.nicEdit-selectTxt']).join(',');
  const translate = root => {
    const elements = [...root.querySelectorAll(labelSelector)];
    if (root.matches?.(labelSelector)) elements.unshift(root);
    elements.forEach(el => {
      if (el.tagName === 'OPTION' && !el.hasAttribute('value')) el.value = el.textContent;
      for (const node of el.childNodes) {
        if (node.nodeType !== Node.TEXT_NODE) continue;
        const key = node.textContent.replace(/\s+/g, ' ').trim();
        if (labels[key]) node.textContent = labels[key];
      }
    });
  };
  translate(document);
  if (window.$j) $j(() => translate(document));
  // O editor de observações também pode ser criado depois de abrir um formulário incorporado.
  new MutationObserver(records => {
    for (const record of records) for (const node of record.addedNodes) {
      if (node.nodeType === Node.ELEMENT_NODE && (node.matches('.nicEdit-selectTxt') || node.querySelector('.nicEdit-selectTxt'))) translate(node);
    }
  }).observe(document.body, { childList: true, subtree: true });

  if (window.$j) {
    $j(document).ajaxComplete(() => translate(document));
    if (window.moment) moment.locale('pt-br');
  }
});
