
let track = document.getElementById("tickerTrack");
let ticker = document.getElementById("ticker");

let speed = 1;  
let position = 0;
let paused = false;

// Duplicate content for infinite loop
track.innerHTML += track.innerHTML;

// Set track width
track.style.width = track.scrollWidth + "px";

function moveTicker() {
    if (!paused) {
        position -= speed;
        track.style.transform = `translateX(${position}px)`;

        if (Math.abs(position) >= track.scrollWidth / 2) {
            position = 0;
        }
    }
    requestAnimationFrame(moveTicker);
}

// Pause on hover
ticker.addEventListener("mouseenter", () => paused = true);
ticker.addEventListener("mouseleave", () => paused = false);

moveTicker();



const faqItems = document.querySelectorAll(".faq-item");

faqItems.forEach((item) => {
    const question = item.querySelector(".faq-question");
    const answer = item.querySelector(".faq-answer");

    question.setAttribute("aria-expanded", "false");

    question.addEventListener("click", () => {

        const isActive = item.classList.contains("active");

        // Close all FAQ items
        faqItems.forEach((faq) => {
            faq.classList.remove("active");

            faq.querySelector(".faq-question")
                .setAttribute("aria-expanded", "false");

            faq.querySelector(".faq-answer").style.display = "none";
        });

        // Open clicked item if it was previously closed
        if (!isActive) {
            item.classList.add("active");

            question.setAttribute("aria-expanded", "true");

            answer.style.display = "block";
        }
    });
});