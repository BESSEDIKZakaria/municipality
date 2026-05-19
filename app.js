"use strict";

console.log("[app.js] script parse started");

// ==============================
// STATE
// ==============================
const state = {
    "non-productive": [],
    "productive": [],
    "in-progress": [],
    pendingDelete: { propertyId: null },
    pendingEdit: { table: null, propertyId: null },
    currentUser: null,
    lookups: { designations: [], usages: [], districts: [] }
};

// ==============================
// API
// ==============================
function getApiBase() {
    const sc = document.querySelector('script[src*="app.js"]');
    if (sc && sc.src) {
        try {
            const u = new URL(sc.src);
            const dir = u.pathname.replace(/\/[^/]+$/, "/");
            return (u.origin + dir + "backend").replace(/\/+$/, "");
        } catch (e) {
            /* ignore */
        }
    }
    return new URL("./backend/", window.location.href).href.replace(/\/+$/, "");
}

const API_BASE = getApiBase();

async function apiFetch(path, options = {}) {
    const url = `${API_BASE}/${path.replace(/^\//, "")}`;
    const { headers: optHeaders, ...rest } = options;
    const method = (rest.method || "GET").toUpperCase();
    const hasBody = rest.body != null && method !== "GET" && method !== "HEAD";
    const res = await fetch(url, {
        cache: "no-store",
        credentials: "include",
        ...rest,
        headers: {
            ...(hasBody ? { "Content-Type": "application/json" } : {}),
            ...(optHeaders || {})
        }
    });
    const ct = res.headers.get("content-type") || "";
    if (!ct.includes("application/json")) {
        throw new Error(
            "خطأ بالخادم: واجهة PHP لا تُرجع JSON. افتح الموقع عبر http://localhost/.../ (XAMPP Apache) وليس Live Server أو file://."
        );
    }

    const body = await res.json();

    if (res.status === 401) {
        console.warn("[apiFetch] 401 (no redirect):", path);
        throw new Error("يجب تسجيل الدخول.");
    }
    if (!res.ok || !body || body.success !== true) {
        const base = body && body.error ? body.error : "حدث خطأ في الاتصال بالخادم";
        const det = body && body.details ? ` (${body.details})` : "";
        throw new Error(base + det);
    }
    return body;
}

async function ensureSession() {
    try {
        const j = await apiFetch("auth_me.php", { method: "GET" });
        state.currentUser = j.data || null;
        return true;
    } catch (e) {
        console.warn("[auth] session unavailable, continuing as guest:", e && e.message ? e.message : e);
        state.currentUser = {
            user_id: 0,
            username: "ضيف",
            role: "CLERK",
            full_name: null
        };
        return true;
    }
}

/**
 * @param {string} selectId
 * @param {Array<Record<string, unknown>>} data
 * @param {string} valueKey
 * @param {string} textKey
 */
function fillSelect(selectId, data, valueKey, textKey) {
    const el = document.getElementById(selectId);
    if (!el) {
        console.warn("[get_lookups] select not found:", selectId);
        return;
    }
    const previous = el.value;
    el.innerHTML = "";
    const def = document.createElement("option");
    def.value = "";
    def.textContent = "-- اختر --";
    el.appendChild(def);
    if (!Array.isArray(data)) {
        console.warn("[get_lookups] fillSelect expected array for", selectId, "got:", data);
        return;
    }
    data.forEach(row => {
        const o = document.createElement("option");
        const v = row[valueKey];
        o.value = v != null && v !== "" ? String(v) : "";
        o.textContent = row[textKey] != null ? String(row[textKey]) : "";
        el.appendChild(o);
    });
    if (previous) {
        el.value = previous;
        if (el.value !== previous) {
            el.value = "";
        }
    }
}

function repopulateLookupSelects() {
    const designations = state.lookups.designations;
    const usages = state.lookups.usages;
    const districts = state.lookups.districts;
    if (!designations.length && !usages.length && !districts.length) {
        return;
    }
    const nonRev = designations.filter(d => Number(d.is_revenue_generating) === 0);
    const rev = designations.filter(d => Number(d.is_revenue_generating) === 1);
    fillSelect("np-designation", nonRev, "designation_id", "name_ar");
    fillSelect("prod-designation", rev, "designation_id", "name_ar");
    fillSelect("ip-designation", designations, "designation_id", "name_ar");
    fillSelect("prod-usage", usages, "usage_id", "name_ar");
    fillSelect("np-district", districts, "district_id", "name_ar");
    fillSelect("prod-district", districts, "district_id", "name_ar");
    fillSelect("ip-district", districts, "district_id", "name_ar");
}

async function loadLookups() {
    console.log("[loadLookups] executing");
    const lookupUrl = new URL("backend/get_lookups.php", window.location.href).href;
    let res;
    try {
        res = await fetch(lookupUrl, { credentials: "include", method: "GET", cache: "no-store" });
    } catch (e) {
        console.error("[get_lookups] network / fetch failed:", e);
        throw e;
    }

    const ct = res.headers.get("content-type") || "";
    if (!ct.includes("application/json")) {
        const reason = `[get_lookups] expected JSON (content-type: "${ct}", status: ${res.status})`;
        console.error(reason);
        throw new Error(reason);
    }

    let j;
    try {
        j = await res.json();
    } catch (e) {
        console.error("[get_lookups] JSON parse failed:", e);
        throw e;
    }

    if (!res.ok) {
        const reason = `[get_lookups] HTTP ${res.status}: ${j && (j.error || j.message) ? String(j.error || j.message) : JSON.stringify(j)}`;
        console.error(reason, j);
        throw new Error(reason);
    }

    if (!j || j.success !== true) {
        const reason = `[get_lookups] API success !== true: ${JSON.stringify(j)}`;
        console.error(reason);
        throw new Error(reason);
    }

    const d = j.data && typeof j.data === "object" ? j.data : {};
    console.log("[get_lookups] received", d);

    state.lookups.designations = Array.isArray(d.designations) ? d.designations : [];
    state.lookups.usages = Array.isArray(d.usages) ? d.usages : [];
    state.lookups.districts = Array.isArray(d.districts) ? d.districts : [];

    if (!Array.isArray(d.designations)) {
        console.warn("[get_lookups] missing or invalid designations array; using []");
    }
    if (!Array.isArray(d.usages)) {
        console.warn("[get_lookups] missing or invalid usages array; using []");
    }
    if (!Array.isArray(d.districts)) {
        console.warn("[get_lookups] missing or invalid districts array; using []");
    }

    repopulateLookupSelects();
    console.log("[loadLookups] done — selects repopulated");
}

async function loadNeighborhoodOptions(selectId, districtId) {
    const el = document.getElementById(selectId);
    if (!el) return;
    el.innerHTML = "<option value=\"\">-- اختر الحي --</option>";
    const streetElId = selectId.replace("neighborhood", "street");
    const streetEl = document.getElementById(streetElId);
    if (streetEl) streetEl.innerHTML = "<option value=\"\">-- اختر الشارع --</option>";
    if (!districtId) return;
    const j = await apiFetch(`get_neighborhoods.php?district_id=${encodeURIComponent(districtId)}`, { method: "GET" });
    const rows = (j && j.data) ? j.data : [];
    rows.forEach(n => {
        const o = document.createElement("option");
        o.value = String(n.neighborhood_id);
        o.textContent = n.name_ar || "";
        el.appendChild(o);
    });
}

async function loadStreetOptions(selectId, neighborhoodId) {
    const el = document.getElementById(selectId);
    if (!el) return;
    el.innerHTML = "<option value=\"\">-- اختر الشارع --</option>";
    if (!neighborhoodId) return;
    const j = await apiFetch(`get_streets.php?neighborhood_id=${encodeURIComponent(neighborhoodId)}`, { method: "GET" });
    const rows = (j && j.data) ? j.data : [];
    rows.forEach(s => {
        const o = document.createElement("option");
        o.value = String(s.street_id);
        o.textContent = s.name_ar || "";
        el.appendChild(o);
    });
}

function wireAddressCascade(prefix) {
    const d = document.getElementById(`${prefix}-district`);
    const n = document.getElementById(`${prefix}-neighborhood`);
    const s = document.getElementById(`${prefix}-street`);
    if (!d || !n || !s || d.dataset.cascadeWired === "1") return;
    d.dataset.cascadeWired = "1";
    d.addEventListener("change", () => {
        loadNeighborhoodOptions(`${prefix}-neighborhood`, d.value).catch(() => {});
    });
    n.addEventListener("change", () => {
        loadStreetOptions(`${prefix}-street`, n.value).catch(() => {});
    });
}

function formatAddressDisplay(row) {
    const parts = [row.district_name, row.neighborhood_name, row.street_name].filter(Boolean);
    const geo = parts.length ? parts.join(" — ") : "";
    const txt = row.address || "";
    const note = row.locationNote ? ` (${row.locationNote})` : "";
    if (geo && txt) return geo + " — " + txt + note;
    if (geo) return geo + note;
    return (txt || "-") + (row.locationNote ? " — " + row.locationNote : "");
}

function buildDefaultIpPaymentRows() {
    const y = new Date().getFullYear();
    return [
        { fiscal_year: y - 1, amount: 0, payment_date: "", note: "" },
        { fiscal_year: y, amount: 0, payment_date: "", note: "" }
    ];
}

function renderIpPaymentRows(rows) {
    const tbody = document.getElementById("ip-payments-tbody");
    if (!tbody) return;
    tbody.innerHTML = (rows || []).map((p, i) => `
    <tr>
      <td><input type="number" class="ip-pay-fy" min="1900" max="2100" value="${p.fiscal_year ?? ""}" /></td>
      <td><input type="number" class="ip-pay-amt" step="0.01" value="${p.amount != null ? p.amount : ""}" /></td>
      <td><input type="date" class="ip-pay-date" value="${p.payment_date || ""}" /></td>
      <td><input type="text" class="ip-pay-note" maxlength="255" value="${escapeHtml(p.note || "")}" /></td>
    </tr>
  `).join("");
}

function collectIpPaymentsFromForm() {
    const tbody = document.getElementById("ip-payments-tbody");
    if (!tbody) return [];
    const out = [];
    tbody.querySelectorAll("tr").forEach(tr => {
        const fy = Number(tr.querySelector(".ip-pay-fy")?.value || 0);
        const amt = tr.querySelector(".ip-pay-amt")?.value;
        const pd = tr.querySelector(".ip-pay-date")?.value || "";
        const note = tr.querySelector(".ip-pay-note")?.value || "";
        if (fy <= 0) return;
        out.push({
            fiscal_year: fy,
            amount: amt === "" || amt == null ? 0 : Number(amt),
            payment_date: pd || null,
            note: note.trim() || null
        });
    });
    return out;
}

async function uploadPendingFiles(inputId, propertyId) {
    const input = document.getElementById(inputId);
    if (!input || !input.files || !input.files.length || !propertyId) return;
    const files = Array.from(input.files);
    for (const f of files) {
        const fd = new FormData();
        fd.append("property_id", String(propertyId));
        fd.append("kind", f.type && f.type.startsWith("image/") ? "PHOTO" : "DOCUMENT");
        fd.append("file", f);
        const res = await fetch(`${API_BASE}/upload_attachment.php`, {
            method: "POST",
            credentials: "include",
            body: fd
        });
        const ct = res.headers.get("content-type") || "";
        if (!ct.includes("application/json")) {
            throw new Error("فشل رفع المرفق.");
        }
        const body = await res.json();
        if (res.status === 401) {
            console.warn("[upload] 401 unauthorized");
            throw new Error("يجب تسجيل الدخول لرفع المرفقات.");
        }
        if (!res.ok || !body.success) {
            throw new Error(body.error || "فشل رفع المرفق");
        }
    }
    input.value = "";
}

function renderAttachmentList(containerId, attachments) {
    const el = document.getElementById(containerId);
    if (!el) return;
    if (!attachments || !attachments.length) {
        el.innerHTML = "";
        return;
    }
    el.innerHTML = attachments.map(a =>
        `<div><a href="${a.file_url}" target="_blank" rel="noopener">${a.file_name || a.file_url}</a> <small>(${a.kind || ""})</small></div>`
    ).join("");
}

function isReadOnlyUser() {
    return state.currentUser && state.currentUser.role === "VIEWER";
}

function escapeHtml(s) {
    return String(s ?? "")
        .replace(/&/g, "&amp;")
        .replace(/"/g, "&quot;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;");
}

async function loadProperties() {
    const json = await apiFetch("get_properties.php", { method: "GET" });
    const rows = (json && json.data) ? json.data : [];

    state["non-productive"] = [];
    state["productive"] = [];
    state["in-progress"] = [];

    rows.forEach(r => {
        const module = String(r.module || "").toUpperCase();
        if (module === "NON_PRODUCTIVE") {
            state["non-productive"].push({
                property_id: Number(r.property_id),
                serial: Number(r.module_serial),
                inventoryNum: r.inventory_number,
                designation_id: r.designation_id,
                propertyType: r.property_type,
                district_id: r.district_id,
                neighborhood_id: r.neighborhood_id,
                street_id: r.street_id,
                district_name: r.district_name,
                neighborhood_name: r.neighborhood_name,
                street_name: r.street_name,
                address: r.address_text,
                locationNote: r.location_note,
                addressDisplay: formatAddressDisplay({
                    district_name: r.district_name,
                    neighborhood_name: r.neighborhood_name,
                    street_name: r.street_name,
                    address: r.address_text,
                    locationNote: r.location_note
                }),
                boundaries: r.boundaries,
                coordinates: r.coordinates,
                area: r.area_m2,
                components: r.components,
                year: r.construction_year,
                attachments: r.attachments || []
            });
        } else if (module === "PRODUCTIVE") {
            state["productive"].push({
                property_id: Number(r.property_id),
                serial: Number(r.module_serial),
                inventoryNum: r.inventory_number,
                designation_id: r.designation_id,
                propertyType: r.property_type,
                usage_id: r.usage_id,
                unitNumber: r.unit_number,
                district_id: r.district_id,
                neighborhood_id: r.neighborhood_id,
                street_id: r.street_id,
                district_name: r.district_name,
                neighborhood_name: r.neighborhood_name,
                street_name: r.street_name,
                address: r.address_text,
                locationNote: r.location_note,
                addressDisplay: formatAddressDisplay({
                    district_name: r.district_name,
                    neighborhood_name: r.neighborhood_name,
                    street_name: r.street_name,
                    address: r.address_text,
                    locationNote: r.location_note
                }),
                buildDate: r.build_date,
                usage: r.usage,
                attachments: r.attachments || []
            });
        } else if (module === "IN_PROGRESS") {
            state["in-progress"].push({
                property_id: Number(r.property_id),
                serial: Number(r.module_serial),
                inventoryNum: r.inventory_number,
                designation_id: r.designation_id,
                propertyType: r.property_type,
                district_id: r.district_id,
                neighborhood_id: r.neighborhood_id,
                street_id: r.street_id,
                district_name: r.district_name,
                neighborhood_name: r.neighborhood_name,
                street_name: r.street_name,
                address: r.address_text,
                locationNote: r.location_note,
                addressDisplay: formatAddressDisplay({
                    district_name: r.district_name,
                    neighborhood_name: r.neighborhood_name,
                    street_name: r.street_name,
                    address: r.address_text,
                    locationNote: r.location_note
                }),
                status: r.status_text,
                deedType: r.deed_type,
                deedNumber: r.deed_number,
                deedDate: r.deed_date,
                deedNotes: r.deed_notes,
                contractAmount: r.contract_amount,
                prevTransfers: r.prev_transfers,
                currTransfers: r.curr_transfers,
                endDate: r.contract_end_date,
                project_payments: r.project_payments || [],
                attachments: r.attachments || []
            });
        }
    });

    renderAll();
}

async function addProperty(module, payload, fileInputId) {
    const out = await apiFetch("add_property.php", {
        method: "POST",
        body: JSON.stringify({ module, ...payload })
    });
    if (!out.data || out.data.verified_in_db !== true) {
        throw new Error("لم يُؤكَّد حفظ السجل في قاعدة البيانات.");
    }
    const pid = out.data.property_id;
    if (fileInputId && pid) {
        await uploadPendingFiles(fileInputId, pid);
    }
    await loadProperties();
}

async function updateProperty(property_id, payload, fileInputId) {
    const out = await apiFetch("update_property.php", {
        method: "POST",
        body: JSON.stringify({ property_id, ...payload })
    });
    if (!out.data || out.data.verified_in_db !== true) {
        throw new Error("لم يُؤكَّد تحديث السجل في قاعدة البيانات.");
    }
    if (fileInputId) {
        await uploadPendingFiles(fileInputId, property_id);
    }
    await loadProperties();
}

async function deleteProperty(property_id) {
    const out = await apiFetch("delete_property.php", {
        method: "POST",
        body: JSON.stringify({ property_id })
    });
    if (!out.data || out.data.deleted !== true) {
        throw new Error("لم يُؤكَّد حذف السجل.");
    }
    await loadProperties();
}

// ==============================
// UTIL
// ==============================
function formatNumber(num) {
    if (num === undefined || num === null || num === "") return "-";
    return Number(num).toLocaleString("ar-DZ");
}

function showToast(message) {
    const toast = document.getElementById("toast");
    if (!toast) {
        console.warn("[toast] #toast missing:", message);
        return;
    }
    toast.textContent = message;
    toast.classList.add("show");
    setTimeout(() => toast.classList.remove("show"), 2800);
}

function openModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.add("active");
}

function closeModal(id) {
    const el = document.getElementById(id);
    if (el) {
        el.classList.remove("active");
        const form = el.querySelector("form");
        if (form) {
            form.reset();
            form.dataset.editId = "";
        }
        repopulateLookupSelects();
    }
}

function badgeUsage(usage) {
    const map = {
        "مستأجر": "badge-rented",
        "شاغر": "badge-vacant",
        "تحت الصيانة": "badge-maintenance"
    };
    const cls = map[usage] || "badge-rented";
    return usage ?
        `<span class="badge ${cls}">${usage}</span>` :
        `-`;
}

// ==============================
// RENDER
// ==============================
function renderNonProductive(data) {
    const tbody = document.getElementById("tbody-non-productive");
    if (!data || data.length === 0) {
        tbody.innerHTML = `<tr class="empty-row"><td colspan="10">لا توجد سجلات مضافة بعد</td></tr>`;
        return;
    }
    tbody.innerHTML = data.map((row, i) => `
    <tr>
      <td>${row.serial}</td>
      <td class="cell-muted">${row.inventoryNum || "-"}</td>
      <td>${row.propertyType || "-"}</td>
      <td>${row.addressDisplay || "-"}</td>
      <td class="cell-muted">${row.boundaries || "-"}</td>
      <td class="cell-muted">${row.coordinates || "-"}</td>
      <td>${row.area ? formatNumber(row.area) : "-"}</td>
      <td>${row.components || "-"}</td>
      <td>${row.year || "-"}</td>
      <td>
        <button class="btn-action edit" data-table="non-productive" data-id="${row.property_id}">تعديل</button>
        <button class="btn-action print-single" data-table="non-productive" data-id="${row.property_id}">طباعة</button>
        <button class="btn-action danger" data-table="non-productive" data-id="${row.property_id}">حذف</button>
      </td>
    </tr>
  `).join("");
}

function renderProductive(data) {
    const tbody = document.getElementById("tbody-productive");
    if (!data || data.length === 0) {
        tbody.innerHTML = `<tr class="empty-row"><td colspan="8">لا توجد سجلات مضافة بعد</td></tr>`;
        return;
    }
    tbody.innerHTML = data.map((row, i) => `
    <tr>
      <td>${row.serial}</td>
      <td class="cell-muted">${row.inventoryNum || "-"}</td>
      <td>${row.propertyType || "-"}</td>
      <td>${row.unitNumber || "-"}</td>
      <td>${row.addressDisplay || "-"}</td>
      <td class="cell-muted">${row.buildDate || "-"}</td>
      <td>${badgeUsage(row.usage)}</td>
      <td>
        <button class="btn-action edit" data-table="productive" data-id="${row.property_id}">تعديل</button>
        <button class="btn-action print-single" data-table="productive" data-id="${row.property_id}">طباعة</button>
        <button class="btn-action danger" data-table="productive" data-id="${row.property_id}">حذف</button>
      </td>
    </tr>
  `).join("");
}

function renderInProgress(data) {
    const tbody = document.getElementById("tbody-in-progress");
    if (!data || data.length === 0) {
        tbody.innerHTML = `<tr class="empty-row"><td colspan="12">لا توجد سجلات مضافة بعد</td></tr>`;
        return;
    }
    tbody.innerHTML = data.map((row, i) => {
        const prev = Number(row.prevTransfers) || 0;
        const curr = Number(row.currTransfers) || 0;
        const total = prev + curr;
        const deedBits = [row.deedType, row.deedNumber, row.deedDate].filter(Boolean);
        const deedLine = (deedBits.length ? deedBits.join(" — ") : "—") +
            (row.deedNotes ? " · " + String(row.deedNotes) : "");
        return `
      <tr>
        <td>${row.serial}</td>
        <td class="cell-muted">${row.inventoryNum || "-"}</td>
        <td>${row.propertyType || "-"}</td>
        <td>${row.addressDisplay || "-"}</td>
        <td>${row.status || "-"}</td>
        <td class="cell-muted">${deedLine}</td>
        <td>${formatNumber(row.contractAmount)}</td>
        <td>${formatNumber(prev)}</td>
        <td>${formatNumber(curr)}</td>
        <td><strong>${formatNumber(total)}</strong></td>
        <td class="cell-muted">${row.endDate || "-"}</td>
        <td>
          <button class="btn-action edit" data-table="in-progress" data-id="${row.property_id}">تعديل</button>
          <button class="btn-action print-single" data-table="in-progress" data-id="${row.property_id}">طباعة</button>
          <button class="btn-action danger" data-table="in-progress" data-id="${row.property_id}">حذف</button>
        </td>
      </tr>
    `;
    }).join("");
}

function renderAll() {
    renderNonProductive(state["non-productive"]);
    renderProductive(state["productive"]);
    renderInProgress(state["in-progress"]);
    updateStats();
}

function updateStats() {
    const ids = ["non-productive", "productive", "in-progress"];
    const cardIds = ["stat-non-productive", "stat-productive", "stat-in-progress"];
    ids.forEach((key, i) => {
        const el = document.querySelector(`#${cardIds[i]} .stat-num`);
        if (el) el.textContent = state[key].length;
    });
}

// ==============================
// SEARCH / FILTER
// ==============================
function filterTable(tableKey, query) {
    const q = query.trim().toLowerCase();
    if (!q) {
        renderTableByKey(tableKey, state[tableKey]);
        return;
    }
    const filtered = state[tableKey].filter(row =>
        Object.values(row).some(val =>
            String(val).toLowerCase().includes(q)
        )
    );
    renderTableByKey(tableKey, filtered);
}

// ==============================
// GLOBAL SEARCH BY رقم الجرد
// ==============================
function globalInventorySearch(query) {
    const q = query.trim().toLowerCase();
    const hintEl = document.getElementById("hero-search-hint");
    const resetBtn = document.getElementById("hero-inv-reset");

    // Clear highlights first
    document.querySelectorAll(".row-inv-match").forEach(r => r.classList.remove("row-inv-match"));

    if (!q) {
        // Restore all tables to full data
        renderAll();
        if (hintEl) { hintEl.textContent = ""; hintEl.className = "hero-search-hint"; }
        if (resetBtn) resetBtn.style.display = "none";
        return;
    }

    if (resetBtn) resetBtn.style.display = "flex";

    let totalFound = 0;
    let firstTable = null;

    // Search by رقم الجرد in all three registers (optional for in-progress)
    ["non-productive", "productive", "in-progress"].forEach(tableKey => {
        const filtered = state[tableKey].filter(row =>
            String(row.inventoryNum || "").toLowerCase().includes(q)
        );
        renderTableByKey(tableKey, filtered);
        if (filtered.length > 0 && !firstTable) firstTable = tableKey;
        totalFound += filtered.length;
    });

    // Hint message
    if (hintEl) {
        if (totalFound === 0) {
            hintEl.textContent = "لم يُعثر على أي سجل بهذا الرقم";
            hintEl.className = "hero-search-hint not-found";
        } else {
            hintEl.textContent = `تم العثور على ${totalFound} سجل — رقم الجرد: "${query.trim()}"`;
            hintEl.className = "hero-search-hint found";
        }
    }

    // Scroll to first matching section
    if (firstTable) {
        setTimeout(() => {
            const section = document.getElementById(firstTable);
            if (section) section.scrollIntoView({ behavior: "smooth", block: "start" });
        }, 120);
    }
}

function renderTableByKey(key, data) {
    if (key === "non-productive") renderNonProductive(data);
    else if (key === "productive") renderProductive(data);
    else if (key === "in-progress") renderInProgress(data);
}

// ==============================
// PRINT (ملحق 29)
// ==============================
function printSingleAnnex(tableKey, propertyId) {
    const row = findRowById(tableKey, propertyId);
    if (!row) return;

    const titles = {
        "non-productive": "الأملاك العقارية غير منتجة للمداخيل",
        "productive": "الأملاك العقارية المنتجة للمداخيل",
        "in-progress": "العقارات في طور الإنجاز"
    };

    const title = titles[tableKey];
    const date = new Date().toLocaleDateString("ar-DZ", { year: "numeric", month: "long", day: "numeric" });
    const addr = r => r.addressDisplay || ((r.address || "") + (r.locationNote ? " — " + r.locationNote : ""));

    let tr = "";
    let headersMap = "";

    if (tableKey === "non-productive") {
        headersMap = `<th>الرقم التسلسلي</th><th>رقم الجرد</th><th>طبيعة الملك</th><th>العنوان</th><th>المكونات</th><th>سنة الإنجاز</th>`;
        tr = `
      <tr>
        <td>${row.serial}</td>
        <td>${row.inventoryNum || ""}</td>
        <td>${row.propertyType || ""}</td>
        <td>${addr(row)}</td>
        <td>${row.components || ""}</td>
        <td>${row.year || ""}</td>
      </tr>
    `;
    } else if (tableKey === "productive") {
        headersMap = `<th>الرقم التسلسلي</th><th>رقم الجرد</th><th>طبيعة الملك</th><th>العنوان</th><th>رقم السكن/المحل</th><th>تاريخ البناء</th><th>الاستغلال</th>`;
        tr = `
      <tr>
        <td>${row.serial}</td>
        <td>${row.inventoryNum || ""}</td>
        <td>${row.propertyType || ""}</td>
        <td>${addr(row)}</td>
        <td>${row.unitNumber || ""}</td>
        <td>${row.buildDate || ""}</td>
        <td>${row.usage || ""}</td>
      </tr>
    `;
    } else {
        const total = (Number(row.prevTransfers) || 0) + (Number(row.currTransfers) || 0);
        const deedBits = [row.deedType, row.deedNumber, row.deedDate].filter(Boolean);
        const deedP = (deedBits.length ? deedBits.join(" — ") : "") + (row.deedNotes ? " · " + row.deedNotes : "");
        headersMap = `<th>الرقم التسلسلي</th><th>رقم الجرد</th><th>طبيعة الملك</th><th>العنوان</th><th>الوضعية</th><th>سند الملك</th><th>مبلغ الصفقات</th><th>الحوالات السابقة</th><th>الحوالات الجارية</th><th>المجموع</th><th>تاريخ الانتهاء</th>`;
        tr = `
        <tr>
          <td>${row.serial}</td>
          <td>${row.inventoryNum || ""}</td>
          <td>${row.propertyType || ""}</td>
          <td>${addr(row)}</td>
          <td>${row.status || ""}</td>
          <td>${deedP}</td>
          <td>${formatNumber(row.contractAmount)}</td>
          <td>${formatNumber(row.prevTransfers)}</td>
          <td>${formatNumber(row.currTransfers)}</td>
          <td>${formatNumber(total)}</td>
          <td>${row.endDate || ""}</td>
        </tr>
      `;
    }

    const win = window.open("", "_blank");
    win.document.write(`
    <!DOCTYPE html>
    <html lang="ar" dir="rtl">
    <head>
      <meta charset="UTF-8" />
      <title>بطاقة الملك - ${row.inventoryNum || row.serial}</title>
      <style>
        body { font-family: 'Cairo', 'Amiri', sans-serif; direction: rtl; padding: 32px; color: #111; }
        h1 { font-size: 18pt; text-align: center; margin-bottom: 6px; }
        .sub { text-align: center; font-size: 10pt; color: #666; margin-bottom: 24px; }
        .annex-label { text-align: center; font-size: 11pt; font-weight: bold; margin-bottom: 20px; border: 1px solid #333; display: inline-block; padding: 4px 20px; }
        table { width: 100%; border-collapse: collapse; font-size: 10pt; }
        th { background: #1a3a2a; color: white; padding: 8px; text-align: right; border: 1px solid #ccc; }
        td { padding: 7px 8px; border: 1px solid #ccc; }
        .footer-note { margin-top: 20px; font-size: 9pt; color: #888; text-align: left; }
      </style>
      <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;700&display=swap" rel="stylesheet" />
    </head>
    <body>
      <h1>البرنامج الإلكتروني لتسيير أملاك البلدية</h1>
      <div class="sub">${title} &mdash; ${date}</div>
      <div style="text-align:center"><span class="annex-label">بطاقة ملك رقم: ${row.inventoryNum || row.serial}</span></div>
      <table>
        <thead><tr>${headersMap}</tr></thead>
        <tbody>${tr}</tbody>
      </table>
      <div class="footer-note">طُبع بتاريخ: ${date}</div>
      <script>window.onload = function() { window.print(); }<\/script>
    </body>
    </html>
  `);
    win.document.close();
}

function printAnnex29(tableKey) {
    const titles = {
        "non-productive": "الأملاك العقارية غير منتجة للمداخيل",
        "productive": "الأملاك العقارية المنتجة للمداخيل",
        "in-progress": "العقارات في طور الإنجاز"
    };

    const data = state[tableKey];
    const title = titles[tableKey];
    const date = new Date().toLocaleDateString("ar-DZ", { year: "numeric", month: "long", day: "numeric" });

    let rows = "";
    const addr = r => r.addressDisplay || ((r.address || "") + (r.locationNote ? " — " + r.locationNote : ""));

    if (tableKey === "non-productive") {
        rows = data.map(r => `
      <tr>
        <td>${r.serial}</td>
        <td>${r.inventoryNum || ""}</td>
        <td>${r.propertyType || ""}</td>
        <td>${addr(r)}</td>
        <td>${r.components || ""}</td>
        <td>${r.year || ""}</td>
      </tr>
    `).join("");
    } else if (tableKey === "productive") {
        rows = data.map(r => `
      <tr>
        <td>${r.serial}</td>
        <td>${r.inventoryNum || ""}</td>
        <td>${r.propertyType || ""}</td>
        <td>${addr(r)}</td>
        <td>${r.unitNumber || ""}</td>
        <td>${r.buildDate || ""}</td>
        <td>${r.usage || ""}</td>
      </tr>
    `).join("");
    } else {
        rows = data.map(r => {
            const total = (Number(r.prevTransfers) || 0) + (Number(r.currTransfers) || 0);
            const deedBits = [r.deedType, r.deedNumber, r.deedDate].filter(Boolean);
            const deedP = (deedBits.length ? deedBits.join(" — ") : "") + (r.deedNotes ? " · " + r.deedNotes : "");
            return `
        <tr>
          <td>${r.serial}</td>
          <td>${r.inventoryNum || ""}</td>
          <td>${r.propertyType || ""}</td>
          <td>${addr(r)}</td>
          <td>${r.status || ""}</td>
          <td>${deedP}</td>
          <td>${formatNumber(r.contractAmount)}</td>
          <td>${formatNumber(r.prevTransfers)}</td>
          <td>${formatNumber(r.currTransfers)}</td>
          <td>${formatNumber(total)}</td>
          <td>${r.endDate || ""}</td>
        </tr>
      `;
        }).join("");
    }

    const headersMap = {
        "non-productive": `<th>الرقم التسلسلي</th><th>رقم الجرد</th><th>طبيعة الملك</th><th>العنوان</th><th>المكونات</th><th>سنة الإنجاز</th>`,
        "productive": `<th>الرقم التسلسلي</th><th>رقم الجرد</th><th>طبيعة الملك</th><th>العنوان</th><th>رقم السكن/المحل</th><th>تاريخ البناء</th><th>الاستغلال</th>`,
        "in-progress": `<th>الرقم التسلسلي</th><th>رقم الجرد</th><th>طبيعة الملك</th><th>العنوان</th><th>الوضعية</th><th>سند الملك</th><th>مبلغ الصفقات</th><th>الحوالات السابقة</th><th>الحوالات الجارية</th><th>المجموع</th><th>تاريخ الانتهاء</th>`
    };
    const printColCount = { "non-productive": 6, "productive": 7, "in-progress": 11 }[tableKey] || 11;

    const win = window.open("", "_blank");
    win.document.write(`
    <!DOCTYPE html>
    <html lang="ar" dir="rtl">
    <head>
      <meta charset="UTF-8" />
      <title>ملحق 29 - ${title}</title>
      <style>
        body { font-family: 'Cairo', 'Amiri', sans-serif; direction: rtl; padding: 32px; color: #111; }
        h1 { font-size: 18pt; text-align: center; margin-bottom: 6px; }
        .sub { text-align: center; font-size: 10pt; color: #666; margin-bottom: 24px; }
        .annex-label { text-align: center; font-size: 11pt; font-weight: bold; margin-bottom: 20px; border: 1px solid #333; display: inline-block; padding: 4px 20px; }
        table { width: 100%; border-collapse: collapse; font-size: 10pt; }
        th { background: #1a3a2a; color: white; padding: 8px; text-align: right; border: 1px solid #ccc; }
        td { padding: 7px 8px; border: 1px solid #ccc; }
        tr:nth-child(even) { background: #f5f5f5; }
        .footer-note { margin-top: 20px; font-size: 9pt; color: #888; text-align: left; }
      </style>
      <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;700&display=swap" rel="stylesheet" />
    </head>
    <body>
      <h1>البرنامج الإلكتروني لتسيير أملاك البلدية</h1>
      <div class="sub">${title} &mdash; ${date}</div>
      <div style="text-align:center"><span class="annex-label">ملحق 29</span></div>
      <table>
        <thead><tr>${headersMap[tableKey]}</tr></thead>
        <tbody>${rows || `<tr><td colspan="${printColCount}" style="text-align:center;padding:20px">لا توجد بيانات</td></tr>`}</tbody>
      </table>
      <div class="footer-note">طُبع بتاريخ: ${date}</div>
      <script>window.onload = function() { window.print(); }<\/script>
    </body>
    </html>
  `);
    win.document.close();
}

// ==============================
// FORM HANDLERS
// ==============================
async function handleNonProductiveSubmit(e) {
    e.preventDefault();
    if (isReadOnlyUser()) {
        showToast("عرض فقط — لا يمكن الحفظ");
        return;
    }
    const fd = new FormData(e.target);
    const payload = {
        inventoryNum: fd.get("inventoryNum"),
        designationId: fd.get("designationId"),
        districtId: fd.get("districtId") || null,
        neighborhoodId: fd.get("neighborhoodId") || null,
        streetId: fd.get("streetId") || null,
        address: fd.get("address"),
        locationNote: fd.get("locationNote"),
        boundaries: fd.get("boundaries"),
        coordinates: fd.get("coordinates"),
        area: fd.get("area"),
        components: fd.get("components"),
        year: fd.get("year")
    };

    const editId = Number(e.target.dataset.editId || 0);
    try {
        if (editId > 0) {
            await updateProperty(editId, payload, "np-attach-file");
            e.target.dataset.editId = "";
        } else {
            await addProperty("NON_PRODUCTIVE", payload, "np-attach-file");
        }
        renderAttachmentList("np-attach-list", []);
        closeModal("modal-non-productive");
        showToast("تم حفظ السجل بنجاح");
    } catch (err) {
        showToast(err.message || "تعذر حفظ السجل");
    }
}

async function handleProductiveSubmit(e) {
    e.preventDefault();
    if (isReadOnlyUser()) {
        showToast("عرض فقط — لا يمكن الحفظ");
        return;
    }
    const fd = new FormData(e.target);
    const payload = {
        inventoryNum: fd.get("inventoryNum"),
        designationId: fd.get("designationId"),
        unitNumber: fd.get("unitNumber"),
        districtId: fd.get("districtId") || null,
        neighborhoodId: fd.get("neighborhoodId") || null,
        streetId: fd.get("streetId") || null,
        address: fd.get("address"),
        locationNote: fd.get("locationNote"),
        buildDate: fd.get("buildDate"),
        usageId: fd.get("usageId")
    };

    const editId = Number(e.target.dataset.editId || 0);
    try {
        if (editId > 0) {
            await updateProperty(editId, payload, "prod-attach-file");
            e.target.dataset.editId = "";
        } else {
            await addProperty("PRODUCTIVE", payload, "prod-attach-file");
        }
        renderAttachmentList("prod-attach-list", []);
        closeModal("modal-productive");
        showToast("تم حفظ السجل بنجاح");
    } catch (err) {
        showToast(err.message || "تعذر حفظ السجل");
    }
}

async function handleInProgressSubmit(e) {
    e.preventDefault();
    if (isReadOnlyUser()) {
        showToast("عرض فقط — لا يمكن الحفظ");
        return;
    }
    const fd = new FormData(e.target);
    const payments = collectIpPaymentsFromForm();
    const payload = {
        inventoryNum: fd.get("inventoryNum"),
        designationId: fd.get("designationId"),
        districtId: fd.get("districtId") || null,
        neighborhoodId: fd.get("neighborhoodId") || null,
        streetId: fd.get("streetId") || null,
        address: fd.get("address"),
        locationNote: fd.get("locationNote"),
        status: fd.get("status"),
        deedType: fd.get("deedType"),
        deedNumber: fd.get("deedNumber"),
        deedDate: fd.get("deedDate"),
        deedNotes: fd.get("deedNotes"),
        contractAmount: fd.get("contractAmount"),
        payments,
        endDate: fd.get("endDate")
    };

    const editId = Number(e.target.dataset.editId || 0);
    try {
        if (editId > 0) {
            await updateProperty(editId, payload, "ip-attach-file");
            e.target.dataset.editId = "";
        } else {
            await addProperty("IN_PROGRESS", payload, "ip-attach-file");
        }
        renderAttachmentList("ip-attach-list", []);
        closeModal("modal-in-progress");
        showToast("تم حفظ السجل بنجاح");
    } catch (err) {
        showToast(err.message || "تعذر حفظ السجل");
    }
}

// ==============================
// DELETE
// ==============================
function confirmDelete(propertyId) {
    state.pendingDelete = { propertyId };
    openModal("modal-delete");
}

async function executeDelete() {
    if (isReadOnlyUser()) {
        showToast("عرض فقط — لا يمكن الحذف");
        return;
    }
    const { propertyId } = state.pendingDelete;
    if (!propertyId) return;
    try {
        await deleteProperty(propertyId);
        closeModal("modal-delete");
        showToast("تم حذف السجل");
    } catch (err) {
        showToast(err.message || "تعذر حذف السجل");
    } finally {
        state.pendingDelete = { propertyId: null };
    }
}

// ==============================
// EDIT
// ==============================
function findRowById(tableKey, propertyId) {
    return (state[tableKey] || []).find(r => Number(r.property_id) === Number(propertyId));
}

function openEdit(tableKey, propertyId) {
    const row = findRowById(tableKey, propertyId);
    if (!row) return;

    if (tableKey === "non-productive") {
        const form = document.getElementById("form-non-productive");
        form.dataset.editId = String(propertyId);
        form.inventoryNum.value = row.inventoryNum || "";
        form.designationId.value = row.designation_id != null ? String(row.designation_id) : "";
        form.districtId.value = row.district_id != null ? String(row.district_id) : "";
        form.address.value = row.address || "";
        form.locationNote.value = row.locationNote || "";
        form.boundaries.value = row.boundaries || "";
        form.coordinates.value = row.coordinates || "";
        form.area.value = row.area ?? "";
        form.components.value = row.components || "";
        form.year.value = row.year ?? "";
        renderAttachmentList("np-attach-list", row.attachments || []);
        (async () => {
            await loadNeighborhoodOptions("np-neighborhood", form.districtId.value);
            form.neighborhoodId.value = row.neighborhood_id != null ? String(row.neighborhood_id) : "";
            await loadStreetOptions("np-street", form.neighborhoodId.value);
            form.streetId.value = row.street_id != null ? String(row.street_id) : "";
        })().catch(() => {});
        openModal("modal-non-productive");
    } else if (tableKey === "productive") {
        const form = document.getElementById("form-productive");
        form.dataset.editId = String(propertyId);
        form.inventoryNum.value = row.inventoryNum || "";
        form.designationId.value = row.designation_id != null ? String(row.designation_id) : "";
        form.unitNumber.value = row.unitNumber || "";
        form.districtId.value = row.district_id != null ? String(row.district_id) : "";
        form.address.value = row.address || "";
        form.locationNote.value = row.locationNote || "";
        form.buildDate.value = row.buildDate || "";
        form.usageId.value = row.usage_id != null ? String(row.usage_id) : "";
        renderAttachmentList("prod-attach-list", row.attachments || []);
        (async () => {
            await loadNeighborhoodOptions("prod-neighborhood", form.districtId.value);
            form.neighborhoodId.value = row.neighborhood_id != null ? String(row.neighborhood_id) : "";
            await loadStreetOptions("prod-street", form.neighborhoodId.value);
            form.streetId.value = row.street_id != null ? String(row.street_id) : "";
        })().catch(() => {});
        openModal("modal-productive");
    } else if (tableKey === "in-progress") {
        const form = document.getElementById("form-in-progress");
        form.dataset.editId = String(propertyId);
        form.inventoryNum.value = row.inventoryNum || "";
        form.designationId.value = row.designation_id != null ? String(row.designation_id) : "";
        form.districtId.value = row.district_id != null ? String(row.district_id) : "";
        form.address.value = row.address || "";
        form.locationNote.value = row.locationNote || "";
        form.status.value = row.status || "";
        form.deedType.value = row.deedType || "";
        form.deedNumber.value = row.deedNumber || "";
        form.deedDate.value = row.deedDate || "";
        form.deedNotes.value = row.deedNotes || "";
        form.contractAmount.value = row.contractAmount ?? "";
        form.endDate.value = row.endDate || "";
        const payRows = (row.project_payments && row.project_payments.length)
            ? row.project_payments.map(p => ({
                fiscal_year: Number(p.fiscal_year),
                amount: Number(p.amount),
                payment_date: p.payment_date || "",
                note: p.note || ""
            }))
            : buildDefaultIpPaymentRows();
        renderIpPaymentRows(payRows);
        renderAttachmentList("ip-attach-list", row.attachments || []);
        (async () => {
            await loadNeighborhoodOptions("ip-neighborhood", form.districtId.value);
            form.neighborhoodId.value = row.neighborhood_id != null ? String(row.neighborhood_id) : "";
            await loadStreetOptions("ip-street", form.neighborhoodId.value);
            form.streetId.value = row.street_id != null ? String(row.street_id) : "";
        })().catch(() => {});
        openModal("modal-in-progress");
    }
}

// ==============================
// NAV HIGHLIGHT
// ==============================
function updateActiveNav() {
    const sections = ["non-productive", "productive", "in-progress"];
    const navLinks = document.querySelectorAll(".nav-link");
    let current = "";
    sections.forEach(id => {
        const el = document.getElementById(id);
        if (el) {
            const rect = el.getBoundingClientRect();
            if (rect.top <= 120) current = id;
        }
    });
    navLinks.forEach(link => {
        link.classList.toggle("active", link.dataset.target === current);
    });
}

// ==============================
// EVENT LISTENERS
// ==============================
async function init() {
    console.log("[init] start", { loadLookups: typeof loadLookups, apiBase: API_BASE });

    if (window.location.protocol === "file:") {
        showToast("افتح المشروع عبر XAMPP (http://localhost/...) وليس كملف مباشر من القرص.");
    }

    const lookupRunner = typeof loadLookups === "function" ? loadLookups : window.loadLookups;
    if (typeof lookupRunner !== "function") {
        console.error("[init] loadLookups is not defined — check that app.js loaded fully (no 404, no syntax error above).");
        showToast("خطأ: لم يُحمَّل app.js بشكل صحيح (loadLookups غير معرّف).");
    } else {
        try {
            await lookupRunner();
        } catch (err) {
            console.error("[loadLookups] failed:", err);
            showToast(err.message || "تعذر تحميل القوائم المرجعية");
        }
    }

    await ensureSession();

    const authLabel = document.getElementById("auth-user-label");
    const logoutBtn = document.getElementById("auth-logout-btn");
    if (authLabel && state.currentUser) {
        authLabel.textContent = `${state.currentUser.username} (${state.currentUser.role})`;
    }
    if (logoutBtn) {
        logoutBtn.addEventListener("click", async () => {
            try {
                await fetch(`${API_BASE}/logout.php`, { method: "GET", credentials: "include" });
            } catch (e) { /* ignore */ }
            window.location.href = "login.html";
        });
    }

    try {
        const health = await apiFetch("health.php", { method: "GET" });
        if (health.database && health.database !== "municipal_assets") {
            showToast(`تحذير: الاتصال بقاعدة «${health.database}» وليس municipal_assets`);
        }
    } catch (err) {
        showToast(err.message || "تعذر التحقق من الخادم أو قاعدة البيانات");
    }

    wireAddressCascade("np");
    wireAddressCascade("prod");
    wireAddressCascade("ip");

    if (isReadOnlyUser()) {
        document.querySelectorAll(".btn-add").forEach(b => { b.style.display = "none"; });
        document.querySelectorAll("#modal-non-productive form .btn-submit, #modal-productive form .btn-submit, #modal-in-progress form .btn-submit")
            .forEach(b => { b.disabled = true; });
        document.querySelectorAll(".btn-action.danger").forEach(b => { b.style.display = "none"; });
        document.querySelectorAll(".btn-action.edit").forEach(b => { b.style.display = "none"; });
        document.querySelectorAll("input[type=file]").forEach(b => { b.disabled = true; });
    }

    loadProperties().catch(err => showToast(err.message || "تعذر تحميل البيانات"));

    // Form submissions
    document.getElementById("form-non-productive").addEventListener("submit", handleNonProductiveSubmit);
    document.getElementById("form-productive").addEventListener("submit", handleProductiveSubmit);
    document.getElementById("form-in-progress").addEventListener("submit", handleInProgressSubmit);

    // Open modals via btn-add
    document.querySelectorAll(".btn-add").forEach(btn => {
        btn.addEventListener("click", () => {
            const mid = btn.dataset.modal;
            if (mid === "modal-in-progress") {
                renderIpPaymentRows(buildDefaultIpPaymentRows());
                renderAttachmentList("ip-attach-list", []);
            }
            if (mid === "modal-non-productive") {
                renderAttachmentList("np-attach-list", []);
            }
            if (mid === "modal-productive") {
                renderAttachmentList("prod-attach-list", []);
            }
            openModal(mid);
        });
    });

    // Close modals via data-modal attribute
    document.querySelectorAll("[data-modal]").forEach(el => {
        if (el.classList.contains("modal-close") || el.classList.contains("btn-cancel")) {
            el.addEventListener("click", () => closeModal(el.dataset.modal));
        }
    });

    // Close modal on overlay click
    document.querySelectorAll(".modal-overlay").forEach(overlay => {
        overlay.addEventListener("click", e => {
            if (e.target === overlay) closeModal(overlay.id);
        });
    });

    // Delete confirm
    document.getElementById("confirm-delete-btn").addEventListener("click", executeDelete);

    // Action buttons (delegated)
    document.addEventListener("click", e => {
        const delBtn = e.target.closest(".btn-action.danger");
        if (delBtn) {
            confirmDelete(Number(delBtn.dataset.id));
            return;
        }

        const editBtn = e.target.closest(".btn-action.edit");
        if (editBtn) {
            openEdit(editBtn.dataset.table, Number(editBtn.dataset.id));
            return;
        }

        const printBtn = e.target.closest(".btn-action.print-single");
        if (printBtn) {
            printSingleAnnex(printBtn.dataset.table, Number(printBtn.dataset.id));
            return;
        }
    });

    // Search (general — per-table)
    document.querySelectorAll(".search-input").forEach(input => {
        input.addEventListener("input", () => filterTable(input.dataset.table, input.value));
    });

    // Hero global inventory search — button click
    const heroBtn = document.getElementById("hero-inv-btn");
    const heroInput = document.getElementById("hero-inv-input");
    const heroReset = document.getElementById("hero-inv-reset");

    if (heroBtn && heroInput) {
        heroBtn.addEventListener("click", () => globalInventorySearch(heroInput.value));
        heroInput.addEventListener("keydown", e => {
            if (e.key === "Enter") { e.preventDefault(); globalInventorySearch(heroInput.value); }
        });
    }

    if (heroReset) {
        heroReset.style.display = "none";
        heroReset.addEventListener("click", () => {
            if (heroInput) heroInput.value = "";
            globalInventorySearch("");
        });
    }

    // Print
    document.querySelectorAll(".btn-print").forEach(btn => {
        btn.addEventListener("click", () => printAnnex29(btn.dataset.table));
    });

    // Nav highlight
    window.addEventListener("scroll", updateActiveNav, { passive: true });
    updateActiveNav();
}

window.loadLookups = loadLookups;
window.repopulateLookupSelects = repopulateLookupSelects;
window.fillSelect = fillSelect;

console.log("[app.js] bootstrap complete", {
    loadLookups: typeof window.loadLookups,
    init: typeof init
});

document.addEventListener("DOMContentLoaded", () => {
    console.log("[app] DOMContentLoaded fired");
    init().catch(err => {
        console.error("[init] unhandled rejection:", err);
    });
});