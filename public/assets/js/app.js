/**
 * ERPLY Integration - Application JavaScript
 */

document.addEventListener('DOMContentLoaded', function() {

    // ─── Flash message auto-dismiss ─────────────────────
    const alerts = document.querySelectorAll('.alert-dismissible');
    alerts.forEach(function(alert) {
        setTimeout(function() {
            const bsAlert = bootstrap.Alert.getOrCreateInstance(alert);
            bsAlert.close();
        }, 5000);
    });

    // ─── Loading overlay helper ─────────────────────────
    window.showLoading = function() {
        let overlay = document.getElementById('loading-overlay');
        if (!overlay) {
            overlay = document.createElement('div');
            overlay.id = 'loading-overlay';
            overlay.className = 'loading-overlay active';
            overlay.innerHTML = '<div class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading...</span></div>';
            document.body.appendChild(overlay);
        } else {
            overlay.classList.add('active');
        }
    };

    window.hideLoading = function() {
        const overlay = document.getElementById('loading-overlay');
        if (overlay) {
            overlay.classList.remove('active');
        }
    };

    // ─── AJAX helper ────────────────────────────────────
    window.apiRequest = function(method, url, data) {
        const options = {
            method: method,
            headers: {
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        };

        if (data && method !== 'GET') {
            options.body = JSON.stringify(data);
        }

        return fetch(url, options)
            .then(function(response) {
                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }
                return response.json();
            });
    };

    // ─── Confirm dangerous actions ──────────────────────
    document.querySelectorAll('[data-confirm]').forEach(function(el) {
        el.addEventListener('click', function(e) {
            if (!confirm(this.getAttribute('data-confirm'))) {
                e.preventDefault();
            }
        });
    });

    // ─── Collapsible Sidebar Sections ───────────────────
    const sidebarSections = document.querySelectorAll('.sidebar-section-header');
    
    sidebarSections.forEach(function(header) {
        header.addEventListener('click', function() {
            const section = this.closest('.sidebar-section');
            
            // Toggle collapsed state
            section.classList.toggle('collapsed');
            
            // Save state to localStorage
            const sectionLabel = this.querySelector('.sidebar-section-label').textContent.trim();
            const isCollapsed = section.classList.contains('collapsed');
            localStorage.setItem('sidebar-section-' + sectionLabel, isCollapsed ? 'collapsed' : 'expanded');
        });
    });

    // Restore collapsed state from localStorage
    document.querySelectorAll('.sidebar-section').forEach(function(section) {
        const label = section.querySelector('.sidebar-section-label');
        if (label) {
            const sectionLabel = label.textContent.trim();
            const savedState = localStorage.getItem('sidebar-section-' + sectionLabel);
            if (savedState === 'collapsed') {
                section.classList.add('collapsed');
            }
        }
    });

    // ─── Scroll to Top Button ───────────────────────────
    const scrollToTopBtn = document.getElementById('scrollToTop');
    
    if (scrollToTopBtn) {
        // Show/hide button based on scroll position
        function toggleScrollButton() {
            if (window.pageYOffset > 300) {
                scrollToTopBtn.classList.add('show');
            } else {
                scrollToTopBtn.classList.remove('show');
            }
        }

        // Check on page load
        toggleScrollButton();

        // Check on scroll
        window.addEventListener('scroll', toggleScrollButton);

        // Scroll to top when clicked
        scrollToTopBtn.addEventListener('click', function() {
            window.scrollTo({
                top: 0,
                behavior: 'smooth'
            });
        });
    }

    // ─── Sidebar Collapse/Expand (Desktop) ──────────────
    const sidebar = document.getElementById('sidebar');
    const mainWrapper = document.querySelector('.main-wrapper');
    const sidebarCollapseBtn = document.getElementById('sidebarCollapseBtn');
    const sidebarExpandBtn = document.getElementById('sidebarExpandBtn');

    if (sidebarCollapseBtn && sidebarExpandBtn && sidebar && mainWrapper) {
        // Check saved state
        const sidebarState = localStorage.getItem('sidebar-collapsed');
        if (sidebarState === 'true') {
            sidebar.classList.add('collapsed');
            mainWrapper.classList.add('sidebar-collapsed');
            sidebarExpandBtn.classList.add('show');
        }

        // Collapse sidebar
        sidebarCollapseBtn.addEventListener('click', function(e) {
            e.stopPropagation();
            sidebar.classList.add('collapsed');
            mainWrapper.classList.add('sidebar-collapsed');
            sidebarExpandBtn.classList.add('show');
            localStorage.setItem('sidebar-collapsed', 'true');
        });

        // Expand sidebar
        sidebarExpandBtn.addEventListener('click', function() {
            sidebar.classList.remove('collapsed');
            mainWrapper.classList.remove('sidebar-collapsed');
            sidebarExpandBtn.classList.remove('show');
            localStorage.setItem('sidebar-collapsed', 'false');
        });
    }

});
