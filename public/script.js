document.addEventListener("DOMContentLoaded", () => {

    // =========================
    // MOBILE NAVIGATION
    // =========================

    const hamburger = document.getElementById("hamburger");
    const navLinks = document.getElementById("nav-links");

    if (hamburger && navLinks) {

        // Open and close navigation
        hamburger.addEventListener("click", (event) => {

            event.stopPropagation();

            const isOpen = navLinks.classList.toggle("active");

            hamburger.classList.toggle("active", isOpen);

            hamburger.setAttribute("aria-expanded", isOpen);

            hamburger.setAttribute(
                "aria-label",
                isOpen ? "Close navigation menu" : "Open navigation menu"
            );

        });

        // Close menu when a navigation link is clicked
        navLinks.querySelectorAll("a").forEach(link => {

            link.addEventListener("click", () => {

                closeMenu();

            });

        });

        // Close menu when clicking outside
        document.addEventListener("click", (event) => {

            if (
                !hamburger.contains(event.target) &&
                !navLinks.contains(event.target)
            ) {

                closeMenu();

            }

        });

        // Close menu when switching to desktop
        window.addEventListener("resize", () => {

            if (window.innerWidth > 768) {

                closeMenu();

            }

        });

        function closeMenu() {

            navLinks.classList.remove("active");

            hamburger.classList.remove("active");

            hamburger.setAttribute("aria-expanded", "false");

            hamburger.setAttribute(
                "aria-label",
                "Open navigation menu"
            );

        }

    }

});