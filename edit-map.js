// Режим разметки для правок: открыть страницу с ?edit. Удалить файл перед запуском сайта.
(() => {
  const BLOCKS = [
    ['#hdr', 'Шапка'], ['#top', 'Первый экран'], ['#why', 'Почему Xterity'],
    ['#services', 'Услуги и цены'], ['#works', 'До и после'], ['#process', 'Как это работает'],
    ['#faq', 'Вопросы'], ['#contacts', 'Контакты'], ['.ftr', 'Подвал'],
    ['#tabbar', 'Нижняя панель'], ['#sheet', 'Форма заявки'],
  ];
  const ITEMS = 'h1,h2,h3,p,.eyebrow,.pr,.lbl-t,.lbl,img,canvas,.fld,.seg,.pick,.chips,.strip,a,button';
  const text = el => (el.innerText || el.alt || el.getAttribute('aria-label') || el.placeholder || '').replace(/\s+/g, ' ').trim().slice(0, 70);
  const css = document.createElement('style');
  css.textContent = `
    .rv{opacity:1!important;transform:none!important}
    #em{position:absolute;left:0;top:0;z-index:99999;pointer-events:none}
    #em b{position:absolute;pointer-events:auto;cursor:copy;font:700 10px/1 system-ui;padding:2px 4px;border-radius:3px;background:#ff2d75;color:#fff;white-space:nowrap}
    #em b.blk{background:#1d4ed8;font-size:12px;padding:4px 7px}
    #em i{position:absolute;outline:1px dashed #ff2d75a0}
    #em i.blk{outline:2px solid #1d4ed8}
    #em-t{position:fixed;left:50%;bottom:90px;transform:translateX(-50%);z-index:100000;background:#111;color:#fff;font:13px system-ui;padding:8px 12px;border-radius:8px;display:none}`;
  document.head.append(css);

  const map = [];
  const setup = () => {
    BLOCKS.forEach(([sel, name], b) => {
      const root = document.querySelector(sel);
      if (!root) return;
      map.push({ ref: String(b), name, el: root, blk: true });
      let n = 0;
      root.querySelectorAll(ITEMS).forEach(el => {
        // ссылки/кнопки, внутри которых уже есть подписанные элементы, не нумеруем отдельно
        if (el.matches('a,button') && el.querySelector('h3,p,.pr')) return;
        if (el.closest('svg')) return;
        map.push({ ref: `${b}.${++n}`, name: text(el), el });
      });
    });
    window.__editMap = map.map(({ ref, name, el }) => ({ ref, tag: el.tagName.toLowerCase(), name }));
    draw();
  };

  const layer = document.createElement('div'); layer.id = 'em';
  const toast = document.createElement('div'); toast.id = 'em-t';
  document.body.append(layer, toast);

  const draw = () => {
    layer.textContent = '';
    if (layer.hidden) return;
    for (const m of map) {
      const r = m.el.getBoundingClientRect();
      if (!r.width || !r.height) continue;
      const x = r.left + scrollX, y = r.top + scrollY;
      const box = document.createElement('i');
      box.className = m.blk ? 'blk' : '';
      Object.assign(box.style, { left: x + 'px', top: y + 'px', width: r.width + 'px', height: r.height + 'px' });
      const tag = document.createElement('b');
      tag.className = m.blk ? 'blk' : '';
      tag.textContent = m.blk ? `${m.ref} · ${m.name}` : m.ref;
      tag.title = m.name;
      Object.assign(tag.style, { left: x + 'px', top: Math.max(0, y - (m.blk ? 0 : 6)) + 'px' });
      tag.onclick = e => {
        e.preventDefault(); e.stopPropagation();
        const s = m.blk ? `Блок ${m.ref} «${m.name}»` : `${m.ref} «${m.name}»`;
        navigator.clipboard?.writeText(s);
        toast.textContent = 'Скопировано: ' + s; toast.style.display = 'block';
        clearTimeout(toast.t); toast.t = setTimeout(() => (toast.style.display = 'none'), 1800);
      };
      layer.append(box, tag);
    }
  };

  let raf;
  const redraw = () => { cancelAnimationFrame(raf); raf = requestAnimationFrame(draw); };
  addEventListener('resize', redraw);
  addEventListener('scroll', redraw, { passive: true });
  addEventListener('click', () => setTimeout(redraw, 400), true);
  addEventListener('keydown', e => { if (e.key === 'e' && !e.target.matches('input,textarea')) { layer.hidden = !layer.hidden; draw(); } });
  // ждём, пока скрипты страницы дорисуют кейсы и чипсы
  addEventListener('load', () => setTimeout(setup, 300));
})();
