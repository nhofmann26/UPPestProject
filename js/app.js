// ============================================================
// Shared JavaScript - every page loads this with:
//   <script src="js/app.js"></script>
// ============================================================

// Menu links for each role. Add new pages here as they are built.
const MENU = {
    manager: [
        { text: "Dashboard", href: "dashboard.html" },
        { text: "Customers", href: "customers.html" }
    ],
    applicator: [
        { text: "My Route", href: "route.html" }
    ]
};

// Call an API file. Pass data to send it as a POST.
//   api("api/jobs.php?action=list").then(jobs => ...)
//   api("api/jobs.php?action=save", job).then(result => ...)
function api(url, data) {
    let options = {};
    if (data) {
        options = {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify(data)
        };
    }
    return fetch(url, options).then(res => res.json());
}

// Make database text safe to put inside innerHTML
function esc(text) {
    let div = document.createElement("div");
    div.innerText = text ?? "";
    return div.innerHTML;
}

// Today's date as "2026-12-01" (local time, for date inputs and API calls)
function todayString() {
    let d = new Date();
    let month = String(d.getMonth() + 1).padStart(2, "0");
    let day = String(d.getDate()).padStart(2, "0");
    return `${d.getFullYear()}-${month}-${day}`;
}

// "2026-12-01 08:05:00" -> "8:05 AM"
function formatTime(dateTime) {
    if (!dateTime) return "";
    return new Date(dateTime.replace(" ", "T"))
        .toLocaleTimeString([], { hour: "numeric", minute: "2-digit" });
}

// "2026-12-01" -> "Tue, Dec 1, 2026"
function formatDate(date) {
    if (!date) return "";
    return new Date(date + "T00:00:00")
        .toLocaleDateString([], { weekday: "short", month: "short", day: "numeric", year: "numeric" });
}

// Link that opens a property's address in Google Maps
function mapLink(property) {
    let address = `${property.address}, ${property.city}, ${property.state} ${property.zip}`;
    return "https://www.google.com/maps/search/?api=1&query=" + encodeURIComponent(address);
}

// The first page each role sees after logging in
function homePage(role) {
    return role === "manager" ? "dashboard.html" : "route.html";
}

// Run at the top of every page except login.
// Sends logged-out users to the login page, blocks the wrong role,
// builds the header menu, and gives back the logged-in user.
//   startPage("manager").then(user => { ...load page data... });
function startPage(requiredRole) {
    return api("api/login.php?action=me").then(user => {
        if (user.error) {
            window.location.href = "index.html";
            return Promise.reject("Not logged in");
        }
        if (requiredRole && user.role !== requiredRole) {
            window.location.href = homePage(user.role);
            return Promise.reject("Wrong role");
        }

        let links = MENU[user.role]
            .map(link => `<a href="${link.href}">${link.text}</a>`)
            .join("");

        document.getElementById("header").innerHTML = `
            <h1>UP Pest</h1>
            <nav>
                ${links}
                <a href="#" onclick="logout()">Log out (${esc(user.name)})</a>
            </nav>
        `;
        return user;
    });
}

function logout() {
    api("api/login.php?action=logout").then(() => {
        window.location.href = "index.html";
    });
}
