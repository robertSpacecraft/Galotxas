(() => {
    const form = document.getElementById('news-editor');
    const list = document.getElementById('news-blocks');
    const summary = document.getElementById('news-errors');
    const status = document.getElementById('news-status');
    const saveState = document.getElementById('news-save-state');
    const submit = form.querySelector('button[type="submit"]');
    const initial = JSON.parse(document.getElementById('news-document').textContent);

    const TYPES = {
        heading: 'Encabezado',
        text: 'Texto',
        image: 'Imagen',
        gallery: 'Galería',
        list: 'Lista',
        button: 'Botón',
        document_link: 'Documento enlazado',
    };
    const MAX_UPLOAD_BYTES = 8 * 1024 * 1024;
    const IMAGE_TYPES = 'image/jpeg,image/png,image/webp';

    // The DOM order is the document order; each block element knows how to read itself.
    const blocks = new WeakMap();
    const images = new Map(initial.images.map((image) => [image.id, image]));
    let dirty = false;
    let uploads = 0;
    let saving = false;
    let dragged = null;
    let nextId = 0;

    const markDirty = () => {
        dirty = true;
        saveState.textContent = 'Hay cambios sin guardar.';
    };

    const announce = (message) => {
        status.textContent = message;
    };

    /** Text only ever reaches the page through text nodes and properties, never as HTML. */
    const create = (tag, properties = {}, ...children) => {
        const element = document.createElement(tag);
        Object.entries(properties).forEach(([name, value]) => {
            if (name.startsWith('on')) {
                element.addEventListener(name.slice(2), value);
            } else if (name in element && ! name.startsWith('aria-')) {
                element[name] = value;
            } else {
                element.setAttribute(name, value);
            }
        });
        element.append(...children);
        return element;
    };

    const button = (text, onclick, className = 'btn btn-sm btn-outline-secondary') => (
        create('button', { type: 'button', className, onclick }, text)
    );

    const field = (labelText, control, help = '') => {
        control.id ||= `news-field-${++nextId}`;
        const wrapper = create(
            'div',
            { className: 'news-field' },
            create('label', { htmlFor: control.id, className: 'form-label' }, labelText),
            control,
        );
        if (help) {
            wrapper.append(create('div', { className: 'form-text' }, help));
        }
        return wrapper;
    };

    const textInput = (value, maxLength) => create('input', {
        type: 'text', className: 'form-control', value: value ?? '', maxLength,
    });

    // --- Requests -----------------------------------------------------------

    const request = async (url, body) => {
        const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
        // The cookie stays valid if the user signs in again from another tab.
        const cookie = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
        if (cookie) {
            body.delete('_token');
            headers['X-XSRF-TOKEN'] = decodeURIComponent(cookie[1]);
        } else {
            body.set('_token', form.elements._token.value);
        }

        let response;
        try {
            response = await fetch(url, { method: 'POST', body, headers, credentials: 'same-origin' });
        } catch {
            throw { errors: { request: ['No se pudo conectar con el servidor. Tus cambios siguen en esta página.'] } };
        }

        const payload = await response.json().catch(() => null);
        if (response.ok && payload && ! response.redirected) {
            return payload;
        }
        if (payload?.errors) {
            throw { errors: payload.errors };
        }

        const messages = {
            401: 'Tu sesión ha caducado. Inicia sesión en otra pestaña y vuelve a guardar desde esta.',
            403: 'Tu cuenta no tiene permiso para hacer este cambio.',
            404: 'La noticia ya no existe.',
            413: 'El envío supera el tamaño máximo permitido.',
        };
        const status = response.redirected || response.status === 419 ? 401 : response.status;
        throw {
            errors: { request: [messages[status] ?? 'No se pudo completar la operación. Tus cambios siguen en esta página.'] },
        };
    };

    const upload = async (file) => {
        if (file.size > MAX_UPLOAD_BYTES) {
            throw { errors: { image: ['La imagen supera el máximo de 8 MB.'] } };
        }

        const body = new FormData();
        body.append('image', file);
        uploads += 1;
        try {
            const image = await request(form.dataset.uploadUrl, body);
            images.set(image.id, { ...image, alt: null, credit: null, source: null, rights_confirmed: false });
            markDirty();
            return image.id;
        } finally {
            uploads -= 1;
        }
    };

    const firstMessage = (failure) => Object.values(failure.errors ?? {}).flat()[0]
        ?? 'No se pudo completar la operación.';

    // --- Links and rich text ------------------------------------------------

    /** Quick feedback only; the server applies the definitive rule. */
    const normalizeUrl = (value) => {
        const url = value.trim();
        const candidate = /^www\./i.test(url) ? `https://${url}` : url;
        return /^(https?:\/\/[^\s\\]+|mailto:[^\s\\]+@[^\s\\]+|\/(?![/\\])[^\s\\]*)$/i.test(candidate) ? candidate : null;
    };

    const URL_HELP = 'Empieza por https://, mailto: o es una ruta interna como /club.';

    const readRichText = (root) => {
        const paragraphs = [];
        let current = [];
        const flush = () => {
            if (current.some(({ text }) => text.trim() !== '')) {
                paragraphs.push(current);
            }
            current = [];
        };
        const push = (text, marks) => {
            const last = current.at(-1);
            if (last && last.bold === marks.bold && last.italic === marks.italic && last.href === marks.href) {
                last.text += text;
            } else {
                current.push({ text, ...marks });
            }
        };
        const walk = (node, marks) => {
            if (node.nodeType === Node.TEXT_NODE) {
                const text = node.data.replace(/[\s\u00a0]+/g, ' ');
                if (text) {
                    push(text, marks);
                }
                return;
            }
            if (node.nodeType !== Node.ELEMENT_NODE) {
                return;
            }
            if (node.tagName === 'BR') {
                push('\n', marks);
                return;
            }

            const next = { ...marks };
            const weight = node.style.fontWeight;
            if (['B', 'STRONG'].includes(node.tagName) || weight === 'bold' || Number(weight) >= 600) {
                next.bold = true;
            }
            if (['I', 'EM'].includes(node.tagName) || node.style.fontStyle === 'italic') {
                next.italic = true;
            }
            if (node.tagName === 'A' && node.getAttribute('href')) {
                next.href = node.getAttribute('href');
            }
            const isBlock = /^(P|DIV|LI|UL|OL|BLOCKQUOTE|PRE|H[1-6])$/.test(node.tagName);
            if (isBlock) {
                flush();
            }
            node.childNodes.forEach((child) => walk(child, next));
            if (isBlock) {
                flush();
            }
        };
        root.childNodes.forEach((child) => walk(child, {}));
        flush();
        return paragraphs;
    };

    const writeRichText = (root, paragraphs) => {
        root.replaceChildren(...paragraphs.map((fragments) => create('p', {}, ...fragments.map((fragment) => {
            let node = document.createDocumentFragment();
            fragment.text.split('\n').forEach((line, index) => {
                if (index > 0) {
                    node.append(document.createElement('br'));
                }
                node.append(line);
            });
            if (fragment.italic) {
                node = create('em', {}, node);
            }
            if (fragment.bold) {
                node = create('strong', {}, node);
            }
            return fragment.href ? create('a', { href: fragment.href }, node) : node;
        }))));
        if (paragraphs.length === 0) {
            root.append(create('p', {}, document.createElement('br')));
        }
    };

    const richText = (paragraphs) => {
        const editor = create('div', {
            className: 'form-control news-rich-text',
            contentEditable: 'true',
            role: 'textbox',
            'aria-multiline': 'true',
            'aria-label': 'Texto del bloque',
        });
        writeRichText(editor, paragraphs);

        let range = null;
        const url = create('input', {
            type: 'text', className: 'form-control form-control-sm', maxLength: 2048, 'aria-label': 'Dirección del enlace',
            placeholder: 'https://…',
        });
        const linkMessage = create('div', { className: 'invalid-feedback', role: 'alert' });
        const selection = () => {
            const current = window.getSelection();
            return current.rangeCount > 0 && editor.contains(current.getRangeAt(0).commonAncestorContainer)
                ? current.getRangeAt(0)
                : null;
        };
        const restore = () => {
            editor.focus();
            const current = window.getSelection();
            current.removeAllRanges();
            current.addRange(range);
        };
        const closeLink = () => {
            linkEditor.hidden = true;
            linkMessage.textContent = '';
        };
        const command = (name, value = null) => {
            document.execCommand(name, false, value);
            markDirty();
        };
        const applyLink = () => {
            const value = normalizeUrl(url.value);
            if (value === null) {
                linkMessage.textContent = `Dirección no válida. ${URL_HELP}`;
                url.focus();
                return;
            }
            restore();
            command('createLink', value);
            closeLink();
        };
        url.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                applyLink();
            } else if (event.key === 'Escape') {
                closeLink();
                restore();
            }
        });
        const linkEditor = create(
            'div',
            { className: 'news-link-editor', hidden: true },
            url,
            button('Aplicar', applyLink, 'btn btn-sm btn-primary'),
            button('Cancelar', () => { closeLink(); restore(); }),
        );
        const linkAt = (current) => {
            const node = current.commonAncestorContainer;
            return (node.nodeType === Node.TEXT_NODE ? node.parentElement : node).closest('a');
        };
        const selectLink = (link) => {
            range = document.createRange();
            range.selectNodeContents(link);
        };
        const openLink = () => {
            const current = selection();
            const link = current && linkAt(current);
            if (link && editor.contains(link)) {
                selectLink(link);
            } else if (current && ! current.collapsed) {
                range = current.cloneRange();
            } else {
                linkMessage.textContent = 'Selecciona primero el texto que quieres enlazar.';
                return;
            }
            linkMessage.textContent = '';
            url.value = link?.getAttribute('href') ?? '';
            linkEditor.hidden = false;
            url.focus();
        };
        const removeLink = () => {
            const current = selection();
            const link = current && linkAt(current);
            if (link && editor.contains(link)) {
                selectLink(link);
                restore();
            }
            command('unlink');
        };

        const toolbar = create(
            'div',
            {
                className: 'news-toolbar',
                role: 'toolbar',
                'aria-label': 'Formato del texto',
                // Keeps the text selection when a button is pressed.
                onmousedown: (event) => event.preventDefault(),
            },
            button('Negrita', () => { editor.focus(); command('bold'); }),
            button('Cursiva', () => { editor.focus(); command('italic'); }),
            button('Enlace', openLink),
            button('Quitar enlace', removeLink),
        );

        editor.addEventListener('focus', () => document.execCommand('defaultParagraphSeparator', false, 'p'));
        editor.addEventListener('beforeinput', (event) => {
            if (event.inputType.startsWith('format') && ! ['formatBold', 'formatItalic'].includes(event.inputType)) {
                event.preventDefault();
            }
        });
        editor.addEventListener('paste', (event) => {
            event.preventDefault();
            const text = event.clipboardData.getData('text/plain')
                .replace(/\r\n?/g, '\n')
                // eslint-disable-next-line no-control-regex
                .replace(/[\u0000-\u0009\u000b-\u001f\u007f]/g, ' ');
            text.split(/\n+/).forEach((line, index) => {
                if (index > 0) {
                    document.execCommand('insertParagraph');
                }
                if (line) {
                    document.execCommand('insertText', false, line);
                }
            });
        });
        editor.addEventListener('drop', (event) => event.preventDefault());
        editor.addEventListener('click', (event) => event.target.closest('a') && event.preventDefault());

        return { element: create('div', {}, toolbar, linkEditor, linkMessage, editor), read: () => readRichText(editor) };
    };

    // --- Images -------------------------------------------------------------

    const imageMetadata = (id) => {
        const bind = (control, name) => {
            const isCheckbox = control.type === 'checkbox';
            control.dataset.imageField = `${id}:${name}`;
            control.addEventListener(isCheckbox ? 'change' : 'input', () => {
                const value = isCheckbox ? control.checked : control.value;
                images.get(id)[name] = value;
                // A duplicated block shows the same image: its details are shared.
                list.querySelectorAll(`[data-image-field="${id}:${name}"]`).forEach((other) => {
                    if (other !== control) {
                        other[isCheckbox ? 'checked' : 'value'] = value;
                    }
                });
            });
            return control;
        };
        const image = images.get(id);
        const rights = bind(create('input', {
            type: 'checkbox', className: 'form-check-input', checked: image.rights_confirmed, id: `news-field-${++nextId}`,
        }), 'rights_confirmed');

        return [
            field('Texto alternativo', bind(textInput(image.alt, 255), 'alt'), 'Obligatorio para publicar.'),
            field('Crédito público (opcional)', bind(textInput(image.credit, 255), 'credit')),
            field(
                'Procedencia privada',
                bind(textInput(image.source, 500), 'source'),
                'Obligatoria para publicar. Nunca se muestra al público.',
            ),
            create(
                'div',
                { className: 'form-check mb-3' },
                rights,
                create(
                    'label',
                    { htmlFor: rights.id, className: 'form-check-label' },
                    'He verificado los derechos y autorizaciones de esta imagen.',
                ),
            ),
        ];
    };

    const fileField = (label, onfiles, multiple = false) => {
        const input = create('input', { type: 'file', className: 'form-control', accept: IMAGE_TYPES, multiple });
        const message = create('div', { className: 'form-text', role: 'status' });
        input.addEventListener('change', async () => {
            const files = [...input.files];
            const failures = [];
            input.disabled = true;
            for (const [index, file] of files.entries()) {
                message.textContent = `Subiendo ${index + 1} de ${files.length}…`;
                try {
                    onfiles(await upload(file));
                } catch (failure) {
                    failures.push(`${file.name}: ${firstMessage(failure)}`);
                }
            }
            input.value = '';
            input.disabled = false;
            message.classList.toggle('text-danger', failures.length > 0);
            message.textContent = failures.length > 0
                ? failures.join(' ')
                : 'Imagen subida. Guarda la noticia para conservarla.';
        });
        return create('div', {}, field(label, input, 'JPEG, PNG o WebP; máximo 8 MB.'), message);
    };

    const imageEditor = (imageId, caption, actions = []) => {
        let id = imageId;
        const element = create('div', { className: 'news-image' });
        const captionInput = textInput(caption, 500);
        const details = create('div');
        const render = () => {
            details.replaceChildren();
            if (id === null) {
                return;
            }
            const image = images.get(id);
            details.append(
                ...(image
                    ? [create('img', { src: image.url, alt: image.alt || 'Vista previa', className: 'news-editor-preview mb-2' }),
                        field('Pie de fotografía (opcional)', captionInput),
                        ...imageMetadata(id)]
                    : [create('p', { className: 'text-danger' }, 'Esta imagen ya no está disponible. Sube otra.')]),
            );
        };
        const picker = fileField(id === null ? 'Subir imagen' : 'Sustituir imagen', (uploaded) => {
            id = uploaded;
            picker.querySelector('label').textContent = 'Sustituir imagen';
            render();
        });
        if (actions.length > 0) {
            element.append(create('div', { className: 'news-image-actions' }, ...actions));
        }
        element.append(details, picker);
        render();

        return { element, read: () => ({ image_id: id, caption: captionInput.value }) };
    };

    const galleryEditor = (items) => {
        const readers = new WeakMap();
        const container = create('div');
        const refresh = () => [...container.children].forEach((item, index, all) => {
            const [up, down] = item.querySelectorAll('.news-image-actions button');
            up.disabled = index === 0;
            down.disabled = index === all.length - 1;
        });
        const add = ({ image_id: id, caption }) => {
            const move = (offset) => (event) => {
                moveElement(editor.element, offset);
                refresh();
                keepFocus(event.currentTarget);
                markDirty();
                announce('Imagen movida.');
            };
            const editor = imageEditor(id, caption, [
                button('Subir posición', move(-1)),
                button('Bajar posición', move(1)),
                button('Quitar', () => {
                    if (window.confirm('¿Quitar esta imagen de la galería?')) {
                        editor.element.remove();
                        refresh();
                        markDirty();
                        announce('Imagen retirada de la galería.');
                        element.querySelector(':scope > div:last-child input')?.focus();
                    }
                }, 'btn btn-sm btn-outline-danger'),
            ]);
            readers.set(editor.element, editor.read);
            container.append(editor.element);
            refresh();
        };
        const element = create(
            'div',
            {},
            container,
            fileField('Añadir imágenes a la galería', (id) => add({ image_id: id, caption: null }), true),
        );
        items.forEach(add);

        return { element, read: () => [...container.children].map((item) => readers.get(item)()) };
    };

    // --- Blocks -------------------------------------------------------------

    const linkFields = (labelText, data, help) => {
        const label = textInput(data.label, 255);
        const url = textInput(data.url, 2048);
        return {
            elements: [field(labelText, label), field('Enlace', url, help)],
            read: () => ({ label: label.value, url: /^www\./i.test(url.value.trim()) ? `https://${url.value.trim()}` : url.value }),
        };
    };

    /** Each editor returns its elements and a reader with the exact shape the server accepts. */
    const editors = {
        heading: (data = { level: 2, text: '' }) => {
            const level = create('select', { className: 'form-select' }, ...[2, 3, 4].map((value) => (
                create('option', { value, selected: value === data.level }, `H${value}`)
            )));
            const text = textInput(data.text, 255);
            return {
                elements: [field('Nivel', level), field('Texto del encabezado', text)],
                read: () => ({ level: Number(level.value), text: text.value }),
            };
        },
        text: (data = { paragraphs: [] }) => {
            const editor = richText(data.paragraphs);
            return { elements: [editor.element], read: () => ({ paragraphs: editor.read() }) };
        },
        image: (data = { image_id: null, caption: null }) => {
            const editor = imageEditor(data.image_id, data.caption);
            return { elements: [editor.element], read: editor.read };
        },
        gallery: (data = { images: [] }) => {
            const editor = galleryEditor(data.images);
            return { elements: [editor.element], read: () => ({ images: editor.read() }) };
        },
        list: (data = { ordered: false, items: [] }) => {
            const ordered = create(
                'select',
                { className: 'form-select' },
                create('option', { value: '0', selected: ! data.ordered }, 'Con viñetas'),
                create('option', { value: '1', selected: data.ordered }, 'Numerada'),
            );
            const items = create('textarea', { className: 'form-control', rows: 5, value: data.items.join('\n') });
            return {
                elements: [field('Tipo de lista', ordered), field('Elementos', items, 'Escribe un elemento por línea.')],
                read: () => ({
                    ordered: ordered.value === '1',
                    items: items.value.split('\n').map((item) => item.trim()).filter(Boolean),
                }),
            };
        },
        button: (data = { label: '', url: '' }) => linkFields('Texto del botón', data, URL_HELP),
        document_link: (data = { label: '', url: '' }) => linkFields(
            'Nombre del documento',
            data,
            'Dirección https:// o ruta interna de un documento ya publicado. Aquí no se suben documentos.',
        ),
    };

    const moveElement = (element, offset) => {
        const sibling = offset < 0 ? element.previousElementSibling : element.nextElementSibling;
        if (sibling) {
            sibling[offset < 0 ? 'before' : 'after'](element);
        }
    };

    /** Moving an element drops the focus, and its button may now be disabled. */
    const keepFocus = (control) => {
        const target = control.disabled ? control.parentElement.querySelector('button:not(:disabled)') : control;
        target?.focus();
    };

    /** First visible control: the rich text block starts with a hidden link field. */
    const focusBlock = (element) => [
        ...element.querySelectorAll('.news-block-body :is(input, select, textarea, [contenteditable])'),
    ].find((control) => control.offsetParent !== null)?.focus();

    const blockElements = () => [...list.querySelectorAll(':scope > .news-block')];

    const refreshBlocks = () => blockElements().forEach((element, index, all) => {
        const { type, title, up, down } = blocks.get(element);
        title.textContent = `${index + 1}. ${TYPES[type]}`;
        element.setAttribute('aria-label', `Bloque ${index + 1}: ${TYPES[type]}`);
        up.disabled = index === 0;
        down.disabled = index === all.length - 1;
    });

    const inserter = (insert) => {
        const types = create('div', { className: 'news-inserter-types', hidden: true });
        const toggle = button('+ Añadir bloque', () => {
            types.hidden = ! types.hidden;
            toggle.setAttribute('aria-expanded', String(! types.hidden));
            if (! types.hidden) {
                types.firstElementChild.focus();
            }
        });
        toggle.setAttribute('aria-expanded', 'false');
        types.append(...Object.entries(TYPES).map(([type, label]) => button(label, () => {
            types.hidden = true;
            toggle.setAttribute('aria-expanded', 'false');
            const element = createBlock(type);
            insert(element);
            refreshBlocks();
            markDirty();
            announce(`Bloque añadido: ${label}.`);
            focusBlock(element);
        }, 'btn btn-sm btn-outline-primary')));
        return create('div', { className: 'news-inserter' }, toggle, types);
    };

    const createBlock = (type, data) => {
        const editor = editors[type](data);
        const title = create('span', { className: 'news-block-title' });
        const error = create('div', { className: 'news-block-error', hidden: true });
        const element = create('section', { className: 'news-block' });
        const move = (offset) => (event) => {
            moveElement(element, offset);
            refreshBlocks();
            keepFocus(event.currentTarget);
            markDirty();
            announce(`Movido a la posición ${blockElements().indexOf(element) + 1}.`);
        };
        const up = button('Subir', move(-1));
        const down = button('Bajar', move(1));
        const handle = create('span', {
            className: 'news-block-handle', draggable: true, title: 'Arrastra para mover', 'aria-hidden': 'true',
        }, '⠿');
        handle.addEventListener('dragstart', (event) => {
            dragged = element;
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('application/x-news-block', 'move');
            event.dataTransfer.setDragImage(card, 10, 10);
            card.classList.add('is-dragging');
        });
        handle.addEventListener('dragend', () => {
            dragged = null;
            card.classList.remove('is-dragging');
            clearDropMarks();
        });
        const card = create(
            'div',
            { className: 'news-block-card' },
            create(
                'div',
                { className: 'news-block-header' },
                handle,
                title,
                up,
                down,
                button('Duplicar', () => {
                    const copy = createBlock(type, editor.read());
                    element.after(copy);
                    refreshBlocks();
                    markDirty();
                    announce('Bloque duplicado.');
                    focusBlock(copy);
                }),
                button('Eliminar', () => {
                    if (! window.confirm('¿Eliminar este bloque? El cambio se aplicará al guardar.')) {
                        return;
                    }
                    const next = element.nextElementSibling ?? element.previousElementSibling;
                    element.remove();
                    refreshBlocks();
                    markDirty();
                    announce('Bloque eliminado.');
                    next?.querySelector('.news-inserter button, button')?.focus();
                }, 'btn btn-sm btn-outline-danger'),
            ),
            error,
            create('div', { className: 'news-block-body' }, ...editor.elements),
        );
        element.append(card, inserter((added) => element.after(added)));
        blocks.set(element, { type, title, up, down, card, error, read: editor.read });
        return element;
    };

    // --- Drag and drop ------------------------------------------------------

    const clearDropMarks = () => blockElements().forEach((element) => {
        element.classList.remove('drop-before', 'drop-after');
    });

    const dropTarget = (event) => {
        const element = event.target.closest?.('.news-block');
        if (! dragged || ! element || element === dragged) {
            return null;
        }
        const box = element.firstElementChild.getBoundingClientRect();
        return { element, before: event.clientY < box.top + box.height / 2 };
    };

    list.addEventListener('dragover', (event) => {
        if (! dragged) {
            return;
        }
        event.preventDefault();
        clearDropMarks();
        const target = dropTarget(event);
        target?.element.classList.add(target.before ? 'drop-before' : 'drop-after');
    });

    list.addEventListener('drop', (event) => {
        if (! dragged) {
            return;
        }
        event.preventDefault();
        const target = dropTarget(event);
        if (target) {
            target.element[target.before ? 'before' : 'after'](dragged);
            refreshBlocks();
            markDirty();
            announce(`Movido a la posición ${blockElements().indexOf(dragged) + 1}.`);
        }
        clearDropMarks();
    });

    // --- Saving -------------------------------------------------------------

    const readDocument = () => {
        const content = blockElements().map((element) => {
            const { type, read } = blocks.get(element);
            return { type, data: read() };
        });
        const cited = new Set(content.flatMap(({ type, data }) => {
            if (type === 'image') {
                return [data.image_id];
            }
            return type === 'gallery' ? data.images.map((image) => image.image_id) : [];
        }));

        return {
            blocks: content,
            images: [...cited].filter((id) => images.has(id)).map((id) => {
                const { alt, credit, source, rights_confirmed: confirmed } = images.get(id);
                return { id, alt, credit, source, rights_confirmed: confirmed };
            }),
        };
    };

    const clearErrors = () => {
        summary.hidden = true;
        summary.replaceChildren();
        form.querySelectorAll('.is-invalid').forEach((control) => {
            control.classList.remove('is-invalid');
            control.removeAttribute('aria-invalid');
        });
        form.querySelectorAll('[data-server-error]').forEach((element) => element.remove());
        blockElements().forEach((element) => {
            const { card, error } = blocks.get(element);
            card.classList.remove('has-error');
            error.hidden = true;
        });
    };

    const showErrors = (errors) => {
        const elements = blockElements();
        Object.entries(errors).forEach(([name, messages]) => {
            const position = name.match(/^blocks\.(\d+)$/);
            const block = position && blocks.get(elements[Number(position[1])]);
            if (block) {
                block.card.classList.add('has-error');
                block.error.textContent = messages.join(' ');
                block.error.hidden = false;
                return;
            }
            const control = document.getElementById(name);
            if (control && form.contains(control) && 'value' in control) {
                control.classList.add('is-invalid');
                control.setAttribute('aria-invalid', 'true');
                control.parentElement.append(create(
                    'div',
                    { className: 'invalid-feedback', 'data-server-error': '' },
                    messages.join(' '),
                ));
            }
        });
        summary.replaceChildren(
            create('strong', {}, 'No se ha guardado la noticia. El contenido sigue en esta página:'),
            create('ul', { className: 'mb-0 mt-2' }, ...Object.values(errors).flat().map((message) => (
                create('li', {}, message)
            ))),
        );
        summary.hidden = false;
        summary.focus();
    };

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (saving) {
            return;
        }
        clearErrors();
        if (uploads > 0) {
            showErrors({ image_upload: ['Espera a que terminen de subirse las imágenes.'] });
            return;
        }

        const body = new FormData(form);
        body.set('document', JSON.stringify(readDocument()));
        saving = true;
        // Nothing can change, nor be uploaded, while the server replaces the document.
        form.inert = true;
        submit.disabled = true;
        submit.textContent = 'Guardando…';
        try {
            const { redirect } = await request(form.action, body);
            dirty = false;
            window.location.assign(redirect);
        } catch (failure) {
            saving = false;
            form.inert = false;
            submit.disabled = false;
            submit.textContent = 'Guardar noticia';
            showErrors(failure.errors ?? { request: ['No se pudo guardar la noticia.'] });
        }
    });

    form.addEventListener('input', markDirty);
    form.addEventListener('change', markDirty);
    list.addEventListener('keydown', (event) => {
        // Enter inside a block field must not save the article.
        if (event.key === 'Enter' && event.target.matches('input:not([type="file"])')) {
            event.preventDefault();
        }
    });
    window.addEventListener('beforeunload', (event) => {
        if (dirty) {
            event.preventDefault();
        }
    });

    list.append(inserter((element) => list.firstElementChild.after(element)));
    initial.blocks.forEach(({ type, data }) => list.append(createBlock(type, data)));
    refreshBlocks();
})();
