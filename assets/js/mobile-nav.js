/**
 * SinNotario.cl — Navegación Móvil Compartida & Switcher Wizard (SOL-0527)
 */
(function () {
    function initMobileNav() {
        const phpNav = document.querySelector('.sn-capsule-nav');
        const nextHeader = document.querySelector('header.fixed.inset-x-0.top-0 > div');
        const headerContainer = document.querySelector('.sn-vault-header-inner') || nextHeader;
        if (!headerContainer || document.querySelector('.sn-mobile-menu-btn')) return;
        // En portada Next.js (index.html) ya existe botón hamburguesa nativo ("Abrir menú"): no duplicarlo
        if (!phpNav && headerContainer.querySelector('button[aria-label*="menú" i], button[aria-label*="menu" i]')) return;

        // Construir lista de enlaces desde .sn-capsule-nav (PHP) o menú estándar (index.html)
        const links = [];
        if (phpNav) {
            phpNav.querySelectorAll('a').forEach(a => {
                links.push({
                    href: a.getAttribute('href') || '#',
                    text: (a.textContent || '').trim(),
                    active: a.classList.contains('active')
                });
            });
        } else {
            links.push(
                { href: '#catalogo', text: 'Catálogo de Contratos', active: false },
                { href: 'subir-documento.php', text: 'Subir mi PDF', active: false },
                { href: 'verificar.php', text: 'Verificar Firma', active: false },
                { href: 'empresas.php', text: 'Empresas B2B', active: false },
                { href: 'mi-cuenta.php', text: 'Mi Bóveda', active: false }
            );
        }

        // Botón hamburguesa
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'sn-mobile-menu-btn';
        btn.setAttribute('aria-label', 'Abrir menú de navegación');
        btn.innerHTML = '<i class="fas fa-bars"></i>';
        // Fallback SVG si FontAwesome no está cargado en portada
        if (!document.querySelector('link[href*="font-awesome"], link[href*="fontawesome"]')) {
            btn.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>';
        }

        const actionsWrap = headerContainer.querySelector('.sn-header-actions, .portal-user-badge');
        if (actionsWrap) {
            actionsWrap.appendChild(btn);
        } else {
            headerContainer.appendChild(btn);
        }

        // Backdrop y Drawer
        const backdrop = document.createElement('div');
        backdrop.className = 'sn-mobile-drawer-backdrop';

        const drawer = document.createElement('nav');
        drawer.className = 'sn-mobile-drawer';
        drawer.setAttribute('aria-label', 'Menú móvil');

        const head = document.createElement('div');
        head.className = 'sn-mobile-drawer-head';
        head.innerHTML = '<span>SinNotario.cl</span>';

        const closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'sn-mobile-drawer-close';
        closeBtn.setAttribute('aria-label', 'Cerrar menú');
        closeBtn.innerHTML = '&times;';
        head.appendChild(closeBtn);
        drawer.appendChild(head);

        links.forEach(item => {
            const a = document.createElement('a');
            a.href = item.href;
            a.className = 'sn-drawer-link' + (item.active ? ' active' : '');
            a.textContent = item.text;
            a.addEventListener('click', closeDrawer);
            drawer.appendChild(a);
        });

        function openDrawer() {
            backdrop.classList.add('open');
            drawer.classList.add('open');
            document.body.style.overflow = 'hidden';
        }
        function closeDrawer() {
            backdrop.classList.remove('open');
            drawer.classList.remove('open');
            document.body.style.overflow = '';
        }

        btn.addEventListener('click', openDrawer);
        closeBtn.addEventListener('click', closeDrawer);
        backdrop.addEventListener('click', closeDrawer);

        document.body.appendChild(backdrop);
        document.body.appendChild(drawer);
    }

    function initWizardMobileSwitch() {
        const wiz = document.querySelector('.wizard-container');
        const wizPanel = wiz?.querySelector('.form-pane, .wizard-panel');
        const prevPanel = wiz?.querySelector('.preview-pane, .preview-panel');
        if (!wiz || !wizPanel || !prevPanel || document.querySelector('.sn-wizard-mobile-switch')) return;

        const bar = document.createElement('div');
        bar.className = 'sn-wizard-mobile-switch';
        bar.innerHTML = `
            <button type="button" class="active" data-mode="edit">✏️ Completar Datos</button>
            <button type="button" data-mode="preview">📄 Ver Documento</button>
        `;
        bar.querySelectorAll('button').forEach(b => {
            b.addEventListener('click', () => {
                bar.querySelectorAll('button').forEach(x => x.classList.remove('active'));
                b.classList.add('active');
                if (b.dataset.mode === 'preview') {
                    wiz.classList.add('sn-mob-view-preview');
                } else {
                    wiz.classList.remove('sn-mob-view-preview');
                }
                window.scrollTo({ top: 0, behavior: 'smooth' });
            });
        });
        wiz.insertBefore(bar, wiz.firstChild);
    }

    function boot() {
        initMobileNav();
        initWizardMobileSwitch();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        // Pequeño defer en Next.js para correr post-hidratación React
        setTimeout(boot, 120);
    }
})();
