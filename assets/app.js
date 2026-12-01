// DraftBoard board view: Gingko-style columns over a card tree.
// State is server-side (SQLite via index.php API); this file only renders
// and sends changes. Selection is a path of card ids from a root downward.
(function () {
  const app = document.getElementById('boardApp');
  if (!app) return;
  const boardId = Number(app.dataset.boardId);
  const csrf = app.dataset.csrf;
  let cards = window.DRAFTBOARD.cards || [];
  let path = []; // selected card ids, one per column depth
  const columnsEl = document.getElementById('columns');

  const byId = (id) => cards.find((c) => c.id === id) || null;
  const childrenOf = (pid) =>
    cards.filter((c) => c.parent_id === pid).sort((a, b) => a.sort_order - b.sort_order || a.id - b.id);
  const roots = () => childrenOf(null);

  async function api(action, fields) {
    const body = new URLSearchParams({ action, csrf, ...fields });
    const res = await fetch('index.php', { method: 'POST', body });
    const data = await res.json().catch(() => ({ ok: false, error: 'Bad response' }));
    if (!data.ok) {
      alert(data.error || 'Request failed');
      throw new Error(data.error || 'Request failed');
    }
    if (data.cards) {
      cards = data.cards;
    }
    return data;
  }

  function render() {
    columnsEl.innerHTML = '';
    // Column 0 = roots; each further column shows children of the selected card.
    let parentId = null;
    for (let depth = 0; ; depth++) {
      const siblings = parentId === null ? roots() : childrenOf(parentId);
      const col = document.createElement('section');
      col.className = 'column';
      const selected = path[depth] != null ? byId(path[depth]) : null;

      siblings.forEach((card, i) => {
        col.appendChild(cardEl(card, i, siblings.length, depth));
      });

      const addBtn = document.createElement('button');
      addBtn.type = 'button';
      addBtn.className = 'add-card';
      addBtn.textContent = '+ Add card';
      addBtn.addEventListener('click', async () => {
        const title = prompt('Title for the new card', 'Untitled card');
        if (title === null) return;
        await api('api_create_card', {
          board_id: boardId,
          parent_id: parentId === null ? '' : parentId,
          title,
          body: '',
        });
        path = path.slice(0, depth);
        render();
      });
      col.appendChild(addBtn);
      columnsEl.appendChild(col);

      if (!selected) break;
      parentId = selected.id;
    }
    // Keep the newest column in view on narrow screens.
    columnsEl.scrollLeft = columnsEl.scrollWidth;
  }

  function cardEl(card, index, count, depth) {
    const el = document.createElement('article');
    el.className = 'card' + (path[depth] === card.id ? ' selected' : '');

    const title = document.createElement('h3');
    title.textContent = card.title;
    el.appendChild(title);

    if (card.body) {
      const body = document.createElement('div');
      body.className = 'card-body';
      body.textContent = card.body;
      el.appendChild(body);
    }

    const kids = childrenOf(card.id);
    if (kids.length) {
      const meta = document.createElement('div');
      meta.className = 'card-meta';
      meta.textContent = kids.length + (kids.length === 1 ? ' card inside' : ' cards inside') + ' ›';
      el.appendChild(meta);
    }

    el.addEventListener('click', () => {
      // While this card is being edited, clicks inside it (title field,
      // body area, buttons) must not trigger selection/navigation.
      if (el.classList.contains('editing')) return;
      path = path.slice(0, depth);
      path[depth] = card.id;
      render();
    });

    const tools = document.createElement('div');
    tools.className = 'card-tools';
    const mkBtn = (label, fn) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.textContent = label;
      b.addEventListener('click', (ev) => { ev.stopPropagation(); fn(b); });
      tools.appendChild(b);
      return b;
    };

    mkBtn('Edit', () => openEditor(el, card, depth));
    mkBtn('↑', async () => { await api('api_move_card', { card_id: card.id, dir: 'up' }); render(); })
      .disabled = index === 0;
    mkBtn('↓', async () => { await api('api_move_card', { card_id: card.id, dir: 'down' }); render(); })
      .disabled = index === count - 1;
    mkBtn('Delete', (b) => {
      if (b.dataset.armed) {
        api('api_delete_card', { card_id: card.id }).then(() => {
          if (path[depth] === card.id) path = path.slice(0, depth);
          render();
        });
      } else {
        b.dataset.armed = '1';
        b.classList.add('danger');
        b.textContent = 'Confirm delete? A backup is saved automatically — restore it any time from Backups.';
        setTimeout(() => { if (b.isConnected) { delete b.dataset.armed; b.classList.remove('danger'); b.textContent = 'Delete'; } }, 4000);
      }
    });

    el.appendChild(tools);
    return el;
  }

  function openEditor(el, card, depth) {
    el.innerHTML = '';
    el.classList.add('editing');
    const t = document.createElement('input');
    t.type = 'text';
    t.value = card.title;
    t.className = 'edit-title';
    const b = document.createElement('textarea');
    b.value = card.body;
    b.rows = 10;
    b.className = 'edit-body';
    // Keep taps/clicks in the fields inside the editor: without this they
    // bubble to the card and read as a navigation click.
    t.addEventListener('click', (ev) => ev.stopPropagation());
    b.addEventListener('click', (ev) => ev.stopPropagation());
    const save = document.createElement('button');
    save.type = 'button';
    save.textContent = 'Save';
    save.addEventListener('click', async (ev) => {
      ev.stopPropagation();
      await api('api_update_card', { card_id: card.id, title: t.value, body: b.value });
      render();
    });
    const cancel = document.createElement('button');
    cancel.type = 'button';
    cancel.textContent = 'Cancel';
    cancel.addEventListener('click', (ev) => { ev.stopPropagation(); render(); });
    el.append(t, b, save, cancel);
    el.addEventListener('click', (ev) => ev.stopPropagation());
    t.focus();
  }

  const switcher = document.getElementById('boardSwitcher');
  if (switcher) {
    switcher.addEventListener('change', () => {
      location.href = 'index.php?page=board&board_id=' + switcher.value;
    });
  }

  render();
})();
