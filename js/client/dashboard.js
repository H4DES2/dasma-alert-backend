const assignedBrgy = window.ASSIGNED_BRGY || "";
let map, markerLayer;
let lastTableHTML = "", lastMapHash = "";

// Dynamic API path: works across root and subfolder environments
const API_PATH = window.location.pathname.includes('/alert/') 
    ? '/alert/admin/admin_actions.php' 
    : '../admin/admin_actions.php';

// 8 Core Incident Types with icons and color accents
const INCIDENT_STYLES = {
    'accident':      { icon: 'bx-car',          color: '#FB8C00' }, // Amber / Orange
    'crime':         { icon: 'bxs-shield',      color: '#1E88E5' }, // Shield Blue
    'environmental': { icon: 'bx-water',        color: '#00ACC1' }, // Cyan / Water
    'fire':          { icon: 'bxs-flame',       color: '#E53935' }, // Fire Red
    'hazard':        { icon: 'bx-error-circle', color: '#FF7043' }, // Coral Hazard
    'health':        { icon: 'bx-virus',        color: '#8E24AA' }, // Purple
    'medical':       { icon: 'bxs-first-aid',   color: '#00897B' }, // Teal / Medical Green
    'rescue':        { icon: 'bxs-shield-plus', color: '#039BE5' }  // Rescue Blue
};

const SEVERITY_COLORS = {
    'critical': '#d32f2f', // Vivid Crimson Red
    'major':    '#e65100', // Deep Orange
    'minor':    '#f59e0b', // Amber / Gold
    'info':     '#0288d1', // Blue
    'pending':  '#757575'  // Slate Grey
};

function getIncidentStyle(type) {
    const key = (type || '').trim().toLowerCase();
    for (const [k, v] of Object.entries(INCIDENT_STYLES)) {
        if (key.includes(k)) return v;
    }
    return { icon: 'bx-error', color: '#d32f2f' };
}

function closeModal(id) { 
    const el = document.getElementById(id);
    if (el) el.style.display = 'none'; 
}

function customAlert(title, message, iconClass = 'bx-info-circle', color = '#1976d2') {
    const icon = document.getElementById('uniModalIcon');
    const titleEl = document.getElementById('uniModalTitle');
    const textEl = document.getElementById('uniModalText');
    const buttons = document.getElementById('uniModalButtons');
    const modal = document.getElementById('universalModal');

    if (!modal) {
        alert(`${title}: ${message}`);
        return;
    }

    if (icon) { icon.className = 'bx ' + iconClass; icon.style.color = color; }
    if (titleEl) titleEl.innerText = title;
    if (textEl) textEl.innerText = message;
    if (buttons) {
        buttons.innerHTML = `<button onclick="closeModal('universalModal')" class="btn-sm" style="flex: 1; padding: 12px; background: ${color}; justify-content: center; box-shadow: none;">OK</button>`;
    }
    modal.style.display = 'flex';
}

function customConfirm(title, message, iconClass, color, confirmCallback) {
    const icon = document.getElementById('uniModalIcon');
    const titleEl = document.getElementById('uniModalTitle');
    const textEl = document.getElementById('uniModalText');
    const buttons = document.getElementById('uniModalButtons');
    const modal = document.getElementById('universalModal');

    if (!modal) {
        if (confirm(`${title}\n\n${message}`)) confirmCallback();
        return;
    }

    if (icon) { icon.className = 'bx ' + iconClass; icon.style.color = color; }
    if (titleEl) titleEl.innerText = title;
    if (textEl) textEl.innerText = message;
    if (buttons) {
        buttons.innerHTML = `
            <button onclick="closeModal('universalModal')" style="flex:1; padding:12px; border-radius:10px; cursor:pointer; border:1px solid #ccc; background:transparent; font-weight:800;">Cancel</button>
            <button id="uniConfirmBtn" class="btn-sm" style="flex: 1; padding: 12px; background: ${color}; justify-content: center;">Proceed</button>
        `;
    }
    modal.style.display = 'flex';
    
    const confirmBtn = document.getElementById('uniConfirmBtn');
    if (confirmBtn) {
        confirmBtn.onclick = function() { 
            closeModal('universalModal'); 
            confirmCallback(); 
        };
    }
}

function getIncidentIcon(type, severity, backupRequested) {
    const style = getIncidentStyle(type);
    const s = (severity || 'pending').toLowerCase();
    const ringColor = SEVERITY_COLORS[s] || SEVERITY_COLORS['pending'];
    
    let isCritical = (s === 'critical' || backupRequested == 1); 
    let pulseClass = isCritical ? 'marker-pulse-critical' : '';

    const iconHtml = `
        <div style="
            position: relative;
            width: 34px;
            height: 34px;
            background: ${style.color};
            border: 2.5px solid ${ringColor};
            border-radius: 50% 50% 50% 0;
            transform: rotate(-45deg);
            box-shadow: 0 3px 8px rgba(0,0,0,0.35);
            display: flex;
            align-items: center;
            justify-content: center;
        ">
            <i class="bx ${style.icon}" style="
                transform: rotate(45deg);
                color: #ffffff;
                font-size: 18px;
            "></i>
        </div>
    `;

    return L.divIcon({ 
        html: iconHtml, 
        className: `custom-leaflet-pin ${pulseClass}`, 
        iconSize: [34, 34], 
        iconAnchor: [17, 34],
        popupAnchor: [0, -32]
    });
}

function dismissBroadcast(id) {
    const banner = document.getElementById('global-broadcast-banner');
    if (banner) banner.remove();

    const date = new Date();
    date.setTime(date.getTime() + (30 * 24 * 60 * 60 * 1000));
    document.cookie = `dismissed_broadcast_id=${id}; expires=${date.toUTCString()}; path=/; SameSite=Lax`;

    const fd = new FormData();
    fd.append('action', 'dismiss_broadcast');
    fd.append('broadcast_id', id);
    fetch(API_PATH, { method: 'POST', body: fd }).catch(err => console.error(err));
}

function fetchWeather() {
    const tempEl = document.getElementById('weather-temp');
    const labelEl = document.getElementById('weather-label');
    if (!tempEl && !labelEl) return;

    fetch('https://api.open-meteo.com/v1/forecast?latitude=14.3294&longitude=120.9368&current=temperature_2m,weather_code&timezone=Asia%2FManila')
        .then(res => res.json())
        .then(w => {
            if (w.current) { 
                const currentTemp = Math.round(w.current.temperature_2m);
                if (tempEl) tempEl.innerText = `Weather: ${currentTemp}°C`; 
                if (labelEl) {
                    const cardEl = labelEl.closest('.kpi-card');
                    const iconEl = cardEl ? cardEl.querySelector('i') : null;
                    if (currentTemp >= 40) {
                        labelEl.innerText = "Extreme Heat Risk";
                        if (cardEl) cardEl.className = "kpi-card red";
                        if (iconEl) { iconEl.className = "bx bxs-hot"; iconEl.style.color = "#d32f2f"; }
                    } else if (w.current.weather_code > 50) {
                        labelEl.innerText = "Rain / Storm Risk";
                        if (cardEl) cardEl.className = "kpi-card blue"; 
                        if (iconEl) { iconEl.className = "bx bxs-cloud-rain"; iconEl.style.color = "#1976d2"; }
                    } else {
                        labelEl.innerText = "Normal Status";
                        if (cardEl) cardEl.className = "kpi-card yellow";
                        if (iconEl) { iconEl.className = "bx bxs-cloud"; iconEl.style.color = "#fbc02d"; }
                    }
                }
            }
        })
        .catch(e => console.log("Weather error:", e));
}

document.addEventListener('DOMContentLoaded', function() {
    const dasmaBounds = [ [14.2600, 120.9000], [14.3800, 120.9800] ];
    map = L.map('dasma-map', { maxBounds: dasmaBounds, maxBoundsViscosity: 1.0, minZoom: 13 }).setView([14.3294, 120.9368], 13);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png').addTo(map);
    markerLayer = L.layerGroup().addTo(map);
    
    setTimeout(() => { if (map) map.invalidateSize(); }, 200);

    fetchWeather();
    fetchLocalData(); 
    setInterval(fetchLocalData, 5000); 
});

function fetchLocalData() {
    if (!assignedBrgy) {
        const tbl = document.getElementById('local-incident-table');
        if (tbl) tbl.innerHTML = '<tr><td colspan="6" style="text-align:center; color:#d32f2f; padding: 40px; font-weight: bold;">No Barangay Assigned to this account.</td></tr>';
        return;
    }
    
    fetch(`${API_PATH}?action=master_sync&brgy=${encodeURIComponent(assignedBrgy)}`) 
        .then(async res => {
            if (!res.ok) throw new Error("HTTP Error " + res.status);
            const rawText = await res.text();
            try { return JSON.parse(rawText); } 
            catch (e) { throw new Error("PHP Output was not JSON."); }
        })
        .then(data => {
            if (data.table && data.table !== lastTableHTML) {
                const tbl = document.getElementById('local-incident-table');
                if (tbl) {
                    tbl.innerHTML = data.table;
                    // Safely apply helper class and mobile indicators without replacing HTML attributes
                    tbl.querySelectorAll('tr').forEach(row => {
                        row.classList.add('clickable-row');
                        let firstCell = row.querySelector('td:first-child');
                        if (firstCell && !firstCell.querySelector('.mobile-expand-icon') && !row.innerText.includes('No active reports')) {
                            firstCell.innerHTML += "<i class='bx bx-chevron-right mobile-expand-icon'></i>";
                        }
                    });
                }
                lastTableHTML = data.table;
            }
            if (data.map && JSON.stringify(data.map) !== lastMapHash) {
                markerLayer.clearLayers();
                data.map.forEach(inc => {
                    if (inc.latitude && inc.longitude) {
                        const sev = (inc.severity || 'Pending').toLowerCase();
                        const sevColor = SEVERITY_COLORS[sev] || SEVERITY_COLORS['pending'];

                        L.marker([inc.latitude, inc.longitude], { 
                            icon: getIncidentIcon(inc.incident_type, inc.severity, inc.backup_requested) 
                        })
                        .addTo(markerLayer)
                        .bindPopup(`<b>${inc.incident_type}</b><br>${inc.barangay}<br><small style="color:${sevColor}; font-weight:bold;">Severity: ${inc.severity || 'Pending'}</small>`);
                    }
                });
                lastMapHash = JSON.stringify(data.map);
            }
        })
        .catch(err => { 
            if (err.message !== "PHP Output was not JSON.") console.error("Sync Error:", err); 
        });

    fetch(`dashboard.php?ajax_kpi=${encodeURIComponent(assignedBrgy)}`)
        .then(async res => {
            if(!res.ok) throw new Error("KPI Network Error");
            return res.json();
        })
        .then(data => {
            const actKpi = document.getElementById('live-kpi-active');
            const depKpi = document.getElementById('live-kpi-deployed');
            const evacKpi = document.getElementById('live-kpi-evac');
            if (actKpi) actKpi.innerText = data.active;
            if (depKpi) depKpi.innerText = data.deployed;
            if (evacKpi) evacKpi.innerText = data.evac;

            const actDet = document.getElementById('kpi-active-details');
            if (actDet) actDet.innerHTML = data.active_details && data.active_details.length ? data.active_details.join('') : '<div style="background:none; border:none; text-align:center; opacity:0.6; padding:10px;">All clear. No active incidents.</div>';
            
            const depDet = document.getElementById('kpi-deployed-details');
            if (depDet) depDet.innerHTML = data.deployed_details && data.deployed_details.length ? data.deployed_details.join('') : '<div style="background:none; border:none; text-align:center; opacity:0.6; padding:10px;">No response teams active.</div>';
            
            const evacDet = document.getElementById('kpi-evacuees-details');
            if (evacDet) evacDet.innerHTML = data.evac_details && data.evac_details.length ? data.evac_details.join('') : '<div style="background:none; border:none; text-align:center; opacity:0.6; padding:10px;">All evacuation centers empty.</div>';
        })
        .catch(e => console.log("KPI Sync Error:", e));
}

function toggleVerifyDropdown(btn) {
    const wrapper = btn.closest('.verify-btn-wrapper');
    const dropdown = wrapper ? wrapper.querySelector('.verify-dropdown') : null;
    if (!dropdown) return;
    const isHidden = dropdown.style.display === 'none' || dropdown.style.display === '';
    
    document.querySelectorAll('.verify-dropdown').forEach(d => d.style.display = 'none');
    dropdown.style.display = isHidden ? 'block' : 'none';
}

function hideVerifyDropdown(btn) { 
    const drop = btn.closest('.verify-dropdown');
    if (drop) drop.style.display = 'none'; 
}

function confirmVerifyIncident(ids, btn = null) {
    if (btn) {
        const drop = btn.closest('.verify-dropdown');
        if (drop) drop.style.display = 'none';
    }
    const fd = new FormData();
    fd.append('action', 'confirm_verify');
    fd.append('incident_id', ids);

    fetch(API_PATH, { method: 'POST', body: fd })
        .then(async r => {
            const rawText = await r.text();
            try {
                return JSON.parse(rawText);
            } catch (e) {
                throw new Error("Server output: " + rawText.substring(0, 120));
            }
        })
        .then(d => { 
            if (d.success) {
                fetchLocalData(); 
            } else {
                customAlert("Error", d.message || "Failed to verify.", "bx-error", "#d32f2f"); 
            }
        })
        .catch(err => {
            console.error("Verify error:", err);
            customAlert("Server Error", err.message, "bx-error", "#d32f2f");
        });
}

function openVerifyModal(ids) {
    document.getElementById('verify_incident_ids').value = ids;
    document.getElementById('verifyModal').style.display = 'flex';
}

function submitVerify() {
    let ids = document.getElementById('verify_incident_ids').value;
    let severity = document.getElementById('verify_severity').value;
    let remarks = document.getElementById('verify_remarks').value;
    let fd = new FormData();
    fd.append('action', 'verify_incident');
    fd.append('incident_id', ids);
    fd.append('severity', severity);
    fd.append('remarks', remarks);
    
    fetch(API_PATH, { method: 'POST', body: fd })
        .then(r => r.text())
        .then(() => { 
            closeModal('verifyModal'); 
            fetchLocalData(); 
        });
}

function openDeployModal(id, name) {
    document.getElementById('dispatch_incident_id').value = id; 
    document.getElementById('dispatch_incident_name').innerText = "Target: " + name;
    document.getElementById('available_teams_list').innerHTML = "<div style='text-align:center; padding:10px; color:#888;'><i class='bx bx-loader-alt bx-spin'></i> Loading units...</div>";
    document.getElementById('dispatchModal').style.display = 'flex';
    
    fetch(API_PATH + "?action=get_available_teams&incident_type=" + encodeURIComponent(name))
        .then(r => r.json())
        .then(data => {
            let html = '';
            if (!data || data.length === 0) { 
                html = "<div style='text-align:center; color:#d32f2f; font-weight:bold; padding: 15px;'>No operational units currently available.</div>"; 
            } else {
                data.forEach(t => {
                    let recBadge = t.is_recommended ? `<span style="background:#388e3c; color:white; padding: 2px 8px; border-radius: 8px; font-size: 0.65rem; font-weight: 900; margin-left: 8px;">⭐ RECOMMENDED</span>` : "";
                    const isDark = document.documentElement.classList.contains('global-dark-mode');
                    let bgStyle = "";
                    if (t.is_recommended) {
                        bgStyle = isDark ? "background: rgba(56, 142, 60, 0.2); border-left: 4px solid #388e3c;" : "background: #f1f8e9; border-left: 4px solid #388e3c;";
                    }
                    html += `<label style="display:flex; align-items:center; gap:12px; padding:12px; border-bottom:1px solid var(--border-color, #edf2f7); cursor:pointer; ${bgStyle}">
                        <input type="checkbox" class="dispatch-team-cb" value="${t.id}" data-name="${t.team_name}" style="transform: scale(1.3);">
                        <span style="font-size:1.05rem;">
                            <b>${t.team_name}</b> <small style="opacity: 0.7;">(${t.team_type})</small> ${recBadge}<br>
                            <span style="color:#1976d2; font-size:0.8rem; font-weight:bold;">📍 ${t.assigned_barangay || 'City-Wide'}</span>
                        </span>
                    </label>`;
                });
            }
            document.getElementById('available_teams_list').innerHTML = html;
        })
        .catch(err => {
            console.error("Error fetching units:", err);
            document.getElementById('available_teams_list').innerHTML = "<div style='text-align:center; color:#d32f2f; padding: 15px;'>Failed to load operational units.</div>";
        });
}

function submitDispatch() {
    let ids = document.getElementById('dispatch_incident_id').value; 
    let cbs = document.querySelectorAll('.dispatch-team-cb:checked');
    if (cbs.length === 0) return customAlert("Selection Required", "Please select at least one unit to deploy.", "bx-error", "#ef4444");

    let teamIds = []; 
    let teamNames = [];
    cbs.forEach(cb => { 
        teamIds.push(cb.value); 
        teamNames.push(cb.getAttribute('data-name')); 
    });

    closeModal('dispatchModal');

    customConfirm("Confirm Dispatch", `Deploy ${teamNames.length} unit(s) to this incident?`, "bxs-truck", "#10b981", function() {
        let fd = new FormData();
        fd.append('action', 'deploy_team');
        fd.append('incident_id', ids); 
        fd.append('team_ids', JSON.stringify(teamIds));
        fd.append('team_names', teamNames.join(", "));

        fetch(API_PATH, { method: 'POST', body: fd })
            .then(async r => {
                const raw = await r.text();
                try {
                    return JSON.parse(raw);
                } catch(e) {
                    throw new Error("Server output was not JSON: " + raw.substring(0, 100));
                }
            })
            .then(d => {
                if (d.success) {
                    if (typeof fetchLocalData === 'function') fetchLocalData();
                } else {
                    customAlert("Dispatch Failed", d.message || "Could not deploy team.", "bx-error", "#ef4444");
                }
            })
            .catch(err => {
                console.error("Dispatch error:", err);
                customAlert("Dispatch Error", err.message || "Failed to communicate with server.", "bx-error", "#ef4444");
            });
    });
}

function cancelDispatch(ids) {
    customConfirm("Recall Units", "Recall units and revert status back to active?", "bx-undo", "#d32f2f", function() {
        let fd = new FormData(); 
        fd.append('action', 'recall_team'); 
        fd.append('incident_id', ids);

        fetch(API_PATH, { method: 'POST', body: fd })
            .then(async r => {
                const rawText = await r.text();
                try {
                    return JSON.parse(rawText);
                } catch (e) {
                    throw new Error("Server output: " + rawText.substring(0, 150));
                }
            })
            .then(d => {
                if (d.success) {
                    fetchLocalData();
                } else {
                    customAlert("Recall Failed", d.message || "Could not recall units.", "bx-error", "#d32f2f");
                }
            })
            .catch(err => {
                console.error("Recall network error:", err);
                fetchLocalData();
            });
    });
}

function recallIncident(incidentId) {
    cancelDispatch(incidentId);
}

function recallCityBackup(incidentId) {
    customConfirm("Recall City Backup?", "Are you sure you want to recall the City Backup unit?", "bx-undo", "#d32f2f", function() {
        let fd = new FormData();
        fd.append('action', 'cancel_backup_dispatch');
        fd.append('incident_id', incidentId);

        fetch(API_PATH, { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => {
                if (d.success) {
                    fetchLocalData();
                } else {
                    customAlert("Error", d.message || "Could not recall backup.", "bx-error", "#d32f2f");
                }
            })
            .catch(err => {
                console.error("Recall city backup error:", err);
                fetchLocalData();
            });
    });
}

function resolveIncident(id) {
    customConfirm("Mark Resolved?", "Close incident and recall units?", "bx-check-shield", "#388e3c", function() {
        let fd = new FormData(); 
        fd.append('action', 'admin_resolve_incident'); 
        fd.append('incident_id', id);
        fetch(API_PATH, { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => { if (d.success) fetchLocalData(); })
            .catch(() => fetchLocalData());
    });
}

function viewEvidence(imagePath, incidentType, brgy, date, time, reporter, logs, extra, backupRequested) { 
    const imgEl = document.getElementById('evidenceImageFull');
    if (imagePath && imagePath !== 'NULL' && imagePath !== 'null' && imagePath.trim() !== '') {
        let cleanUrl = imagePath.trim();
        if (cleanUrl.startsWith('/http')) cleanUrl = cleanUrl.substring(1);
        if (!cleanUrl.startsWith('http://') && !cleanUrl.startsWith('https://')) {
            const path = cleanUrl.replace(/^\/?(dasma_api\/|dasma-api\/)?/, '');
            cleanUrl = 'https://res.cloudinary.com/wyxsiraw/image/upload/' + path;
        }
        if (imgEl) {
            imgEl.src = cleanUrl;
            imgEl.style.display = 'inline-block';
        }
    } else { 
        if (imgEl) imgEl.style.display = 'none'; 
    }
    
    const captionEl = document.getElementById('evidenceCaption');
    if (captionEl) {
        captionEl.innerHTML = `
            <div style="font-weight: 900; font-size: 1.1rem; margin-bottom: 5px;">${incidentType} in Brgy. ${brgy}</div>
            <div style="font-size: 0.85rem; font-weight: 800; margin-bottom: 5px;">Reported by ${reporter} at ${time}</div>
            <div style="font-style: italic; font-size: 0.95rem;">"${logs}"</div>
        `;
    }
    document.getElementById('evidenceModal').style.display = 'flex'; 
    
    if (backupRequested == 1) { 
        setTimeout(() => { 
            customAlert("🚨 URGENT: BACKUP REQUESTED 🚨", "Immediate assistance requested!", "bxs-error", "#d32f2f"); 
        }, 300); 
    }
}

function rejectIncident(id, typeName = '') {
    const idsInput = document.getElementById('reject_incident_ids');
    const display = document.getElementById('reject_incident_display');
    const catSelect = document.getElementById('reject_category');
    const notes = document.getElementById('reject_notes');
    
    if (idsInput) idsInput.value = id;
    if (display) display.innerText = typeName ? `"${typeName}" (ID #${id})` : `Incident #${id}`;
    if (catSelect) catSelect.value = 'False Alarm';
    if (notes) notes.value = '';

    const modal = document.getElementById('rejectModal');
    if (modal) modal.style.display = 'flex';
}

function submitRejectIncident() {
    const id = document.getElementById('reject_incident_ids')?.value;
    const reasonCategory = document.getElementById('reject_category')?.value || 'False Alarm';
    const notes = document.getElementById('reject_notes')?.value.trim() || '';

    if (!id) return;

    closeModal('rejectModal');

    const fd = new FormData();
    fd.append('action', 'reject_incident');
    fd.append('incident_id', id);
    fd.append('reason_category', reasonCategory);
    fd.append('notes', notes);

    fetch(API_PATH, { method: 'POST', body: fd })
        .then(async r => {
            const raw = await r.text();
            try { return JSON.parse(raw); } 
            catch(e) { throw new Error(raw.substring(0, 100)); }
        })
        .then(d => {
            if (d.success) {
                fetchLocalData();
            } else {
                customAlert("Reject Failed", d.message || "Could not reject report.", "bx-error", "#d32f2f");
            }
        })
        .catch(err => {
            console.error("Reject error:", err);
            customAlert("Server Error", "Failed to communicate with server.", "bx-error", "#d32f2f");
        });
}

function requestBackup(id) {
    customConfirm("Request Backup?", "Alert City Superadmin?", "bxs-error-circle", "#f57c00", function() {
        let fd = new FormData(); 
        fd.append('action', 'request_backup'); 
        fd.append('incident_id', id);
        fetch(API_PATH, { method: 'POST', body: fd })
            .then(r => r.json())
            .then(d => { if (d.success) fetchLocalData(); });
    });
}

document.querySelectorAll('.kpi-card').forEach(card => {
    card.addEventListener('click', function() {
        if (window.innerWidth <= 768) {
            const isExpanded = this.classList.contains('mobile-expanded');
            document.querySelectorAll('.kpi-card').forEach(c => c.classList.remove('mobile-expanded'));
            if (!isExpanded) this.classList.add('mobile-expanded');
        }
    });
});

function openMobileModal(row) {
    if (window.innerWidth > 768) return; 
    
    const cells = row.querySelectorAll('td');
    if (cells.length < 6) return;

    const bodyEl = document.getElementById('m-incident-body');
    if (!bodyEl) return;
    
    let html = '';
    html += `<div class="mobile-detail-box"><small class="mobile-label">Time</small>${cells[0].innerHTML}</div>`;
    html += `<div class="mobile-detail-box"><small class="mobile-label">Location</small>${cells[1].innerHTML}</div>`;
    html += `<div class="mobile-detail-box"><small class="mobile-label">Incident Type</small>${cells[2].innerHTML}</div>`;
    html += `<div class="mobile-detail-box" style="text-align: center;"><small class="mobile-label">Evidence</small>${cells[3].innerHTML}</div>`;
    html += `<div class="mobile-detail-box" style="text-align: center;"><small class="mobile-label">Severity & Status</small>${cells[4].innerHTML}</div>`;
    html += `<div style="margin-top: 5px;"><small class="mobile-label">Actions</small><div class="m-actions-container" style="display:flex; flex-direction:column; gap:10px; width:100%;">${cells[5].innerHTML}</div></div>`;

    bodyEl.innerHTML = html;
    
    let actionContainer = bodyEl.querySelector('.m-actions-container');
    if (actionContainer) {
        let actionBtnContainer = actionContainer.querySelector('.action-btn-container');
        if (actionBtnContainer) actionBtnContainer.style.width = '100%';
        
        actionContainer.querySelectorAll('button').forEach(b => { 
            b.style.width = '100%'; b.style.justifyContent = 'center'; 
        });
        
        let verifyWrapper = actionContainer.querySelector('.verify-btn-wrapper');
        if(verifyWrapper) verifyWrapper.style.width = '100%';
    }

    bodyEl.querySelectorAll('.mobile-expand-icon').forEach(icon => icon.style.display = 'none');
    document.getElementById('mobileIncidentModal').style.display = 'flex';
}

function toggleCluster(key) {
    const rows = document.querySelectorAll(`.cluster-row-${key}`);
    const icon = document.getElementById(`icon_${key}`);
    rows.forEach(r => {
        r.style.display = (r.style.display === 'none' || r.style.display === '') ? 'table-row' : 'none';
    });
    if (icon) {
        if (icon.classList.contains('bx-folder-plus')) {
            icon.classList.replace('bx-folder-plus', 'bx-folder-minus');
        } else {
            icon.classList.replace('bx-folder-minus', 'bx-folder-plus');
        }
    }
}

function toggleBackupRow(id) {
    const row = document.getElementById(`backup-row-${id}`);
    if (row) {
        row.style.display = (row.style.display === 'none' || row.style.display === '') ? 'table-row' : 'none';
    }
}

function escalateToSuperadmin(incidentId) {
    const idInput = document.getElementById('escalate_incident_id');
    const reasonInput = document.getElementById('escalate_reason');
    const presetSelect = document.getElementById('escalate_reason_preset');

    if (idInput) idInput.value = incidentId;
    if (reasonInput) reasonInput.value = "No local response units available.";
    if (presetSelect) presetSelect.selectedIndex = 0;

    const modal = document.getElementById('escalateModal');
    if (modal) modal.style.display = 'flex';
}

function submitEscalateToSuperadmin() {
    const incidentId = document.getElementById('escalate_incident_id')?.value;
    const reason = document.getElementById('escalate_reason')?.value.trim() || 'No local response units available.';
    const btn = document.getElementById('btnConfirmEscalate');

    if (!incidentId) return;

    if (btn) {
        btn.disabled = true;
        btn.innerHTML = "<i class='bx bx-loader-alt bx-spin'></i> Escalating...";
    }

    const fd = new FormData();
    fd.append('action', 'escalate_to_superadmin');
    fd.append('incident_id', incidentId);
    fd.append('reason', reason);

    fetch(API_PATH, { method: 'POST', body: fd })
        .then(async res => {
            const raw = await res.text();
            try { return JSON.parse(raw); } 
            catch (e) { throw new Error("Server error: " + raw.substring(0, 100)); }
        })
        .then(data => {
            closeModal('escalateModal');
            if (data.success) {
                customAlert("Escalated", "Incident transferred to CDRRMO Superadmin Command Center.", "bx-check-shield", "#388e3c");
                fetchLocalData();
            } else {
                customAlert("Escalation Failed", data.message || "Could not escalate incident.", "bx-error", "#d32f2f");
            }
        })
        .catch(err => {
            closeModal('escalateModal');
            customAlert("Network Error", err.message, "bx-error", "#d32f2f");
        })
        .finally(() => {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = "Confirm Escalation";
            }
        });
}

function cancelEscalation(incidentId) {
    customConfirm("Cancel Backup Request?", "Dismiss this backup request and return the incident to normal status?", "bx-undo", "#d32f2f", function() {
        const fd = new FormData();
        fd.append('action', 'cancel_escalation');
        fd.append('incident_id', incidentId);

        fetch(API_PATH, { method: 'POST', body: fd })
            .then(async res => {
                const raw = await res.text();
                try { return JSON.parse(raw); }
                catch (e) { throw new Error("Server error: " + raw.substring(0, 100)); }
            })
            .then(data => {
                if (data.success) {
                    customAlert("Backup Dismissed", "Backup request has been cancelled.", "bx-check", "#388e3c");
                    fetchLocalData();
                } else {
                    customAlert("Error", data.message || "Failed to cancel backup.", "bx-error", "#d32f2f");
                }
            })
            .catch(err => {
                customAlert("Network Error", err.message, "bx-error", "#d32f2f");
            });
    });
}

window.cancelEscalation = cancelEscalation;
window.submitEscalateToSuperadmin = submitEscalateToSuperadmin;
window.openDeployModal = openDeployModal;
window.submitDispatch = submitDispatch;
window.cancelDispatch = cancelDispatch;
window.recallIncident = recallIncident;
window.recallCityBackup = recallCityBackup;
window.openVerifyModal = openVerifyModal;
window.submitVerify = submitVerify;
window.toggleVerifyDropdown = toggleVerifyDropdown;
window.hideVerifyDropdown = hideVerifyDropdown;
window.rejectIncident = rejectIncident;
window.submitRejectIncident = submitRejectIncident;
window.requestBackup = requestBackup;
window.resolveIncident = resolveIncident;
window.viewEvidence = viewEvidence;
window.openMobileModal = openMobileModal;
window.closeModal = closeModal;
window.confirmVerifyIncident = confirmVerifyIncident;
window.toggleCluster = toggleCluster;
window.toggleBackupRow = toggleBackupRow;
window.dismissBroadcast = dismissBroadcast;