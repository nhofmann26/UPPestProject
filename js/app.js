// ============================================================
// Shared JavaScript - every page loads this with:
//   <script src="js/app.js"></script>
// ============================================================

// Menu links for each role. Add new pages here as they are built.
const MENU = {
    manager: [
        { text: "Dashboard", href: "dashboard.html" },
        { text: "Customers", href: "customers.html" },
        { text: "Log Past Visit", href: "backfill.html" },
        { text: "Products", href: "products.html" },
        { text: "Reports", href: "reports.html" }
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

// ---------- Service blocks (used by the visit form and the past-visit form) ----------
// One block per service: gallons sprayed (once, for the whole tank) + the
// products used. Mixed products show their concentrate from the gallons;
// as-is products (bait) ask how many were used.
// Pages call setProductList(products) once before adding blocks.

let productList = [];

function setProductList(products) {
    productList = products;
}

// Gallons are logged rounded UP to the nearest half gallon (3.2 -> 3.5)
function roundUpHalf(gallons) {
    return Math.ceil(gallons * 2) / 2;
}

// Add a service block to a container. key = job_service_id or type_id.
function addServiceBlock(container, key, name, defaultProductId) {
    container.insertAdjacentHTML("beforeend", `
        <div class="card service-block" data-key="${key}">
            <h3>${esc(name)}</h3>
            <label>Gallons sprayed</label>
            <input type="number" class="gallons" step="0.5" min="0"
                   oninput="updateServiceBlock(this.closest('.service-block'))">
            <div class="gallons-note muted"></div>
            <div class="product-rows"></div>
            <button type="button" class="secondary"
                    onclick="addProductRow(this.closest('.service-block'))">+ Add product</button>
            <label>Notes for ${esc(name)}</label>
            <textarea class="service-notes" rows="1"></textarea>
        </div>
    `);
    let block = container.lastElementChild;
    addProductRow(block, defaultProductId);
    return block;
}

// One product line in a service block
function addProductRow(block, productId) {
    let options = productList.map(p => `
        <option value="${p.product_id}" data-rate="${p.mix_rate ?? ""}" data-unit="${esc(p.unit)}"
                ${p.product_id == productId ? "selected" : ""}>${esc(p.name)}</option>
    `).join("");

    block.querySelector(".product-rows").insertAdjacentHTML("beforeend", `
        <div class="product-row">
            <label>Product</label>
            <select class="product" onchange="updateProductRow(this.parentElement)">${options}</select>
            <div class="amount-wrap">
                <label class="amount-label"></label>
                <input type="number" class="amount" step="1" min="0">
            </div>
            <div class="calc muted"></div>
            <button type="button" class="link-button" onclick="this.parentElement.remove()">Remove</button>
        </div>
    `);
    updateProductRow(block.querySelector(".product-rows").lastElementChild);
}

// Gallons changed: show the rounding, then update every product's math
function updateServiceBlock(block) {
    let gallons = parseFloat(block.querySelector(".gallons").value);
    let note = "";
    if (gallons > 0 && roundUpHalf(gallons) !== gallons) {
        note = `Will be logged as ${roundUpHalf(gallons)} gal (rounded up to the half gallon)`;
    }
    block.querySelector(".gallons-note").innerText = note;
    block.querySelectorAll(".product-row").forEach(updateProductRow);
}

// Mixed product: show its concentrate. As-is product: ask how many.
function updateProductRow(row) {
    let option = row.querySelector(".product").selectedOptions[0];
    let rate = option.dataset.rate;
    let unit = option.dataset.unit;
    let gallons = parseFloat(row.closest(".service-block").querySelector(".gallons").value);

    if (rate !== "") {
        row.querySelector(".amount-wrap").style.display = "none";
        row.querySelector(".calc").innerText = gallons > 0
            ? `= ${(roundUpHalf(gallons) * rate).toFixed(2)} ${unit} (${parseFloat(rate)} ${unit}/gal)`
            : "Enter gallons sprayed above";
    } else {
        row.querySelector(".amount-wrap").style.display = "block";
        row.querySelector(".amount-label").innerText = `How many used (${unit})`;
        row.querySelector(".calc").innerText = "";
    }
}

// Read one block in the format the API expects
function readServiceBlock(block) {
    let products = [];
    block.querySelectorAll(".product-row").forEach(row => {
        let option = row.querySelector(".product").selectedOptions[0];
        if (option.dataset.rate !== "") {
            products.push({ product_id: option.value });
        } else {
            let amount = row.querySelector(".amount").value;
            if (amount !== "") products.push({ product_id: option.value, amount_used: amount });
        }
    });

    return {
        gallons_applied: block.querySelector(".gallons").value,
        notes: block.querySelector(".service-notes").value,
        products: products
    };
}

// "overspray" / "ineffective" -> a label with an icon (never color alone)
function flagLabel(flag) {
    if (flag === "overspray")   return `<span class="badge flag">&#9888; Overspray</span>`;
    if (flag === "ineffective") return `<span class="badge flag">&#9888; Ineffective risk</span>`;
    return "";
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
