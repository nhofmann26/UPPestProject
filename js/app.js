// Shared JavaScript loaded by every page

// Menu links for each role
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

// Call an API file, passing data sends a POST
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

// Make database text safe for innerHTML
function esc(text) {
    if (text === null || text === undefined) {
        return "";
    }
    let div = document.createElement("div");
    div.innerText = text;
    return div.innerHTML;
}

// A date as text like 2026-12-04
function dateString(d) {
    // padStart adds a leading 0 like 03
    let month = String(d.getMonth() + 1).padStart(2, "0");
    let day = String(d.getDate()).padStart(2, "0");
    return `${d.getFullYear()}-${month}-${day}`;
}

// Empty text in place of a missing value, for filling in form boxes
function orBlank(value) {
    if (value === null || value === undefined) {
        return "";
    }
    return value;
}

// Today's date for date boxes and API calls
function todayString() {
    return dateString(new Date());
}

// Show a time like 8:05 AM
function formatTime(dateTime) {
    if (!dateTime) {
        return "";
    }
    return new Date(dateTime.replace(" ", "T"))
        .toLocaleTimeString([], { hour: "numeric", minute: "2-digit" });
}

// Show a date like Tue, Dec 1, 2026
function formatDate(date) {
    if (!date) {
        return "";
    }
    return new Date(date + "T00:00:00")
        .toLocaleDateString([], { weekday: "short", month: "short", day: "numeric", year: "numeric" });
}

// Find the item in a list whose id field matches, or null
function findById(list, field, id) {
    for (let i = 0; i < list.length; i++) {
        if (list[i][field] == id) {
            return list[i];
        }
    }
    return null;
}

// Google Maps link for a property
function mapLink(property) {
    let address = `${property.address}, ${property.city}, ${property.state} ${property.zip}`;
    return "https://www.google.com/maps/search/?api=1&query=" + encodeURIComponent(address);
}

// Service blocks for the visit form and the past visit form
// Gallons once per service, then the products used
// Pages call setProductList once before adding blocks

let productList = [];

function setProductList(products) {
    productList = products;
}

// Round up to the nearest half gallon
function roundUpHalf(gallons) {
    return Math.ceil(gallons * 2) / 2;
}

// Add a service block, key is the job service id or type id
function addServiceBlock(container, key, name, defaultProductId) {
    // insertAdjacentHTML adds the block at the end without redrawing the others
    // closest finds the service block this input is in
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
    let options = "";
    productList.forEach(p => {
        let rate = "";
        if (p.mix_rate !== null) {
            rate = p.mix_rate;
        }
        let selected = "";
        if (p.product_id == productId) {
            selected = "selected";
        }
        options += `
            <option value="${p.product_id}" data-rate="${rate}" data-unit="${esc(p.unit)}" ${selected}>${esc(p.name)}</option>
        `;
    });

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

// Gallons changed, update the rounding note and product math
function updateServiceBlock(block) {
    let gallons = parseFloat(block.querySelector(".gallons").value);
    let note = "";
    if (gallons > 0 && roundUpHalf(gallons) !== gallons) {
        note = `Will be logged as ${roundUpHalf(gallons)} gal (rounded up to the half gallon)`;
    }
    block.querySelector(".gallons-note").innerText = note;
    block.querySelectorAll(".product-row").forEach(row => {
        updateProductRow(row);
    });
}

// Mixed products show concentrate, bait products ask how many
function updateProductRow(row) {
    // selectedOptions[0] is the chosen product, dataset reads its data-rate and data-unit
    let option = row.querySelector(".product").selectedOptions[0];
    let rate = option.dataset.rate;
    let unit = option.dataset.unit;
    let gallons = parseFloat(row.closest(".service-block").querySelector(".gallons").value);

    if (rate !== "") {
        row.querySelector(".amount-wrap").style.display = "none";
        if (gallons > 0) {
            let concentrate = (roundUpHalf(gallons) * rate).toFixed(2);
            row.querySelector(".calc").innerText = `= ${concentrate} ${unit} (${parseFloat(rate)} ${unit}/gal)`;
        } else {
            row.querySelector(".calc").innerText = "Enter gallons sprayed above";
        }
    } else {
        row.querySelector(".amount-wrap").style.display = "block";
        row.querySelector(".amount-label").innerText = `How many used (${unit})`;
        row.querySelector(".calc").innerText = "";
    }
}

// Read one block for the API
function readServiceBlock(block) {
    let products = [];
    block.querySelectorAll(".product-row").forEach(row => {
        let option = row.querySelector(".product").selectedOptions[0];
        if (option.dataset.rate !== "") {
            products.push({ product_id: option.value });
        } else {
            let amount = row.querySelector(".amount").value;
            if (amount !== "") {
                products.push({ product_id: option.value, amount_used: amount });
            }
        }
    });

    return {
        gallons_applied: block.querySelector(".gallons").value,
        notes: block.querySelector(".service-notes").value,
        products: products
    };
}

// Warning label with an icon and words
function flagLabel(flag) {
    if (flag === "overspray") {
        return `<span class="badge flag">&#9888; Overspray</span>`;
    }
    if (flag === "ineffective") {
        return `<span class="badge flag">&#9888; Ineffective risk</span>`;
    }
    return "";
}

// Day arrows
// Back and forward buttons for date boxes with the day-arrows class
// They fire the normal change event so the page reloads

function addDayArrows(input) {
    let wrapper = document.createElement("div");
    wrapper.className = "date-step";
    input.parentNode.insertBefore(wrapper, input);
    wrapper.innerHTML = `
        <button type="button" class="secondary" aria-label="Previous day" onclick="shiftDay(this, -1)">&#9664;</button>
        <button type="button" class="secondary" aria-label="Next day" onclick="shiftDay(this, 1)">&#9654;</button>
    `;
    wrapper.insertBefore(input, wrapper.lastElementChild); // between the two buttons
}

function shiftDay(button, days) {
    let input = button.parentElement.querySelector("input[type=date]");
    if (!input.value) {
        input.value = todayString();
    }
    let parts = input.value.split("-");
    let year = parseInt(parts[0]);
    let month = parseInt(parts[1]);
    let day = parseInt(parts[2]);
    let d = new Date(year, month - 1, day + days);
    input.value = dateString(d);
    // dispatchEvent runs the change code as if the user picked it
    input.dispatchEvent(new Event("change"));
}

// First page each role sees after logging in
function homePage(role) {
    if (role === "manager") {
        return "dashboard.html";
    }
    return "route.html";
}

// Run at the top of every page except login
// Checks the login and role, then builds the menu
function startPage(requiredRole) {
    return api("api/login.php?action=me").then(user => {
        if (user.error) {
            window.location.href = "index.html";
            // Promise.reject stops the rest of the page from loading
            return Promise.reject("Not logged in");
        }
        if (requiredRole && user.role !== requiredRole) {
            window.location.href = homePage(user.role);
            return Promise.reject("Wrong role");
        }

        let links = "";
        MENU[user.role].forEach(link => {
            links += `<a href="${link.href}">${link.text}</a>`;
        });

        document.querySelectorAll("input[type=date].day-arrows").forEach(input => {
            addDayArrows(input);
        });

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
