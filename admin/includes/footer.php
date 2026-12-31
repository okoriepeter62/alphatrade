document.addEventListener("DOMContentLoaded", function () {

    // Get the sidebar elements.
    const sidebar = document.getElementById("adminSidebar");
    const toggleButton = document.getElementById("sidebarToggle");
    const overlay = document.getElementById("sidebarOverlay");

    // Stop if the page does not contain the admin layout.
    if (!sidebar || !toggleButton || !overlay) {
        return;
    }

    // Open sidebar.
    function openSidebar() {
        sidebar.classList.add("open");
        overlay.classList.add("active");

        toggleButton.setAttribute("aria-expanded", "true");
        document.body.style.overflow = "hidden";
    }

    // Close sidebar.
    function closeSidebar() {
        sidebar.classList.remove("open");
        overlay.classList.remove("active");

        toggleButton.setAttribute("aria-expanded", "false");
        document.body.style.overflow = "";
    }

    // Toggle sidebar.
    toggleButton.addEventListener("click", function () {

        if (sidebar.classList.contains("open")) {
            closeSidebar();
        } else {
            openSidebar();
        }

    });

    // Close sidebar when overlay is clicked.
    overlay.addEventListener("click", closeSidebar);

    // Close sidebar when a navigation link is clicked.
    sidebar.querySelectorAll(".nav-link").forEach(function (link) {

        link.addEventListener("click", function () {

            if (window.innerWidth <= 768) {
                closeSidebar();
            }

        });

    });

    // Close sidebar when Escape is pressed.
    document.addEventListener("keydown", function (event) {

        if (event.key === "Escape") {
            closeSidebar();
        }

    });

    // Close sidebar when screen becomes larger.
    window.addEventListener("resize", function () {

        if (window.innerWidth > 768) {
            closeSidebar();
        }

    });

});