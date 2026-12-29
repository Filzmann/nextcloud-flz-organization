/**
 * Organization Services — Organigramm und Struktur-Editor (Admin)
 *
 * Portiert aus dem archivierten localbase (Commit 1f3a890, 2026-10-13):
 * HierarchyBoard (SVG-Organigramm mit Zoom/Pan, Drag&Drop-Hierarchiekanten,
 * visuelle diagramOrder-Umordnung) und OrganizationExporter (Draw.io/PNG/PDF,
 * clientseitig als Blob-Download). Ergänzung: Editoren für Bereiche und
 * Organisationsteams. Autosave der Struktur-Sektionen an den Admin-Endpunkt
 * (CSRF via requesttoken); serverseitig wird der gesamte Payload erneut
 * validiert (Zyklus-, Referenz- und Pflichtrollen-Prüfung).
 */

(function(window, document, undefined) {
    'use strict';

    var OCA = window.OCA = window.OCA || {};
    var app = OCA.FlzOrganization = OCA.FlzOrganization || {};

    function t(text) {
        return typeof window.t === 'function' ? window.t('flz_organization', text) : text;
    }

    function esc(value) {
        return String(value == null ? '' : value)
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#039;');
    }

    function clone(value) {
        return JSON.parse(JSON.stringify(value));
    }

    /**
     * Zweck: Rendert und bearbeitet direkte Organisationskanten per Tastatur und Drag-and-drop.
     * Vertrag: Die clientseitige Zyklusprüfung dient der Rückmeldung; der Server validiert den Payload erneut.
     */
    function HierarchyBoard(container, onChange) {
        this.container = container;
        this.onChange = onChange || function() {};
        this.roles = {};
        this.areas = {};
        this.hierarchy = {};
        this.diagramOrder = [];
        this.positions = {};
        this.leadership = { roles: {}, multiPersons: [] };
        this.draggedRole = '';
        this.draggedNode = null;
        this.selectedEdge = null;
        this.connectionFrame = null;
        this.zoom = 100;
        this.pan = null;
        var self = this;
        container.addEventListener('click', function(event) { self.onClick(event); });
        container.addEventListener('keydown', function(event) { self.onKeydown(event); });
        // Globale Ebene: Entf/Escape für die ausgewählte Kante auch bei Fokus auf body
        // (Chrome fokussiert SVG-Elemente nicht per Mausklick).
        if (document.addEventListener) document.addEventListener('keydown', function(event) { self.onGlobalKeydown(event); });
        container.addEventListener('pointerdown', function(event) { self.startPan(event); });
        container.addEventListener('pointermove', function(event) { self.movePan(event); });
        container.addEventListener('pointerup', function(event) { self.finishPan(event); });
        container.addEventListener('pointercancel', function(event) { self.finishPan(event); });
        container.addEventListener('dragstart', function(event) { self.startDrag(event); });
        container.addEventListener('dragenter', function(event) { self.overTarget(event); });
        container.addEventListener('dragover', function(event) { self.overTarget(event); });
        container.addEventListener('dragleave', function(event) { self.leaveTarget(event); });
        container.addEventListener('drop', function(event) { self.dropRole(event); });
        // dragend als Fallback: Manche Browser feuern trotz gecancetten dragover (pd=true,
        // de=link) auf der Zielkarte beim Loslassen kein drop, sondern nur dragend.
        // Dann die Kante über die Pointer-Position des dragend setzen.
        container.addEventListener('dragend', function(event) { self.endDrag(event); });
        if (window.addEventListener) window.addEventListener('resize', function() { self.scheduleConnections(); });
    }

    // Raster-Konstanten für Auto-Layout und Drop-Positionierung (ungeskalierte Canvas-px).
    HierarchyBoard.CARD_WIDTH = 200;
    HierarchyBoard.CARD_HEIGHT = 140;
    HierarchyBoard.PAD = 20;
    HierarchyBoard.GAP_X = 40;
    HierarchyBoard.GAP_Y = 50;

    HierarchyBoard.prototype.set = function(roles, hierarchy, areas, diagramOrder, positions, leadership) {
        this.roles = clone(roles || {});
        this.hierarchy = clone(hierarchy || {});
        this.areas = clone(areas || {});
        this.diagramOrder = clone(diagramOrder || []);
        this.positions = clone(positions && !Array.isArray(positions) ? positions : {});
        this.setLeadership(leadership);
        this.ensurePositions();
        this.render('');
    };

    /**
     * Besetzung der Leitungsebene (staffBlock-Rollen) aus der Admin-Dateninsel.
     * Struktur: { roles: { roleKey: { occupants: [...], areas: { areaKey: [...] } } }, multiPersons: [...] }
     */
    HierarchyBoard.prototype.setLeadership = function(leadership) {
        this.leadership = leadership && leadership.roles ? leadership : { roles: {}, multiPersons: [] };
        if (!this.leadership.multiPersons) this.leadership.multiPersons = [];
    };

    /**
     * Personen zur Besetzung eines Knotens: bei bereichsbezogenen Karten die
     * bereichsspezifische Liste, sonst die Rollenliste. Liefert null, wenn keine
     * Leitungsebene hinterlegt ist.
     */
    HierarchyBoard.prototype.leadershipPersons = function(node) {
        var lead = this.leadership && this.leadership.roles ? this.leadership.roles[node.roleKey] : null;
        if (!lead) return null;
        if (node.areaKey && lead.areas && lead.areas[node.areaKey]) return lead.areas[node.areaKey];
        return lead.occupants || [];
    };

    HierarchyBoard.prototype.isMultiAssigned = function(uid) {
        var multi = this.leadership.multiPersons || [];
        for (var i = 0; i < multi.length; i++) {
            if (multi[i].uid === uid) return true;
        }
        return false;
    };

    HierarchyBoard.prototype.get = function() { return clone(this.hierarchy); };

    HierarchyBoard.prototype.getPositions = function() { return clone(this.positions); };

    /**
     * Visuelle Knotenreihenfolge: Kartenposition (zeilenweise von oben nach unten,
     * innerhalb der Zeile von links nach rechts). Die reine Hierarchie ergibt sich
     * dagegen ausschließlich aus den Kanten (levels()).
     */
    HierarchyBoard.prototype.sortedNodesByPosition = function() {
        var positions = this.positions;
        return this.diagramNodes(this.sortedRoleKeys()).slice().sort(function(a, b) {
            var pa = positions[a.id] || { x: 0, y: 0 };
            var pb = positions[b.id] || { x: 0, y: 0 };
            return (pa.y - pb.y) || (pa.x - pb.x);
        });
    };

    HierarchyBoard.prototype.getDiagramOrder = function() {
        return this.sortedNodesByPosition().map(function(node) { return node.id; });
    };

    /**
     * Fehlende Kartenpositionen per Auto-Layout vorbelegen: Ebenen kommen aus den
     * Kanten (levels()), die Links-rechts-Reihenfolge innerhalb der Ebene aus der
     * bisherigen diagramOrder. So landen bestehende Organigramme in einem
     * sinnvollen Ausgangszustand, bevor frei verschoben wird.
     */
    HierarchyBoard.prototype.ensurePositions = function() {
        var roleKeys = this.sortedRoleKeys();
        var nodes = this.diagramNodes(roleKeys);
        var missing = nodes.filter(function(node) { return !this.positions[node.id]; }, this);
        if (!missing.length) return;
        var levelByRole = {};
        this.levels(roleKeys).forEach(function(level, levelIndex) {
            level.forEach(function(roleKey) { levelByRole[roleKey] = levelIndex; });
        });
        var perLevel = {};
        missing.forEach(function(node) {
            var levelIndex = levelByRole[node.roleKey] || 0;
            var slot = (perLevel[levelIndex] = (perLevel[levelIndex] || 0) + 1);
            this.positions[node.id] = {
                x: HierarchyBoard.PAD + slot * (HierarchyBoard.CARD_WIDTH + HierarchyBoard.GAP_X),
                y: HierarchyBoard.PAD + levelIndex * (HierarchyBoard.CARD_HEIGHT + HierarchyBoard.GAP_Y),
            };
        }, this);
    };

    HierarchyBoard.prototype.diagramSize = function() {
        var width = 600;
        var height = 320;
        var self = this;
        this.diagramNodes(this.sortedRoleKeys()).forEach(function(node) {
            var pos = self.positions[node.id] || { x: 0, y: 0 };
            width = Math.max(width, pos.x + HierarchyBoard.CARD_WIDTH + HierarchyBoard.PAD);
            height = Math.max(height, pos.y + HierarchyBoard.CARD_HEIGHT + HierarchyBoard.PAD);
        });
        return { width: width, height: height };
    };

    /** Setzt die freie Canvas-Position eines Knotens (Koordinaten auf >= 0 begrenzt). */
    HierarchyBoard.prototype.moveNodeTo = function(nodeId, x, y) {
        if (!nodeId) return;
        this.positions[nodeId] = {
            x: Math.max(0, Math.round(Number(x) || 0)),
            y: Math.max(0, Math.round(Number(y) || 0)),
        };
        this.render(t('Die Position wurde geändert.'));
        this.onChange();
    };

    /** Tastatur-Verschiebung eines Knotens um (dx, dy) — barrierefreie Alternative zum Ziehen. */
    HierarchyBoard.prototype.moveNode = function(nodeId, dx, dy) {
        var pos = this.positions[nodeId] || { x: 0, y: 0 };
        this.moveNodeTo(nodeId, pos.x + (Number(dx) || 0), pos.y + (Number(dy) || 0));
    };

    /** Loslass-Position eines Move-Drags in ungeskalierte Diagramm-Koordinaten umrechnen. */
    HierarchyBoard.prototype.dropPosition = function(event) {
        if (typeof event.clientX !== 'number' || typeof event.clientY !== 'number') return null;
        var diagram = this.container.querySelector('[data-hierarchy-diagram]');
        if (!diagram || typeof diagram.getBoundingClientRect !== 'function') return null;
        var bounds = diagram.getBoundingClientRect();
        var scale = this.zoom / 100;
        return {
            x: Math.max(0, Math.round((event.clientX - bounds.left) / scale - HierarchyBoard.CARD_WIDTH / 2)),
            y: Math.max(0, Math.round((event.clientY - bounds.top) / scale - HierarchyBoard.CARD_HEIGHT / 2)),
        };
    };

    HierarchyBoard.prototype.normalizeZoom = function(value) {
        return Math.max(50, Math.min(150, Math.round(Number(value) / 10) * 10));
    };

    HierarchyBoard.prototype.setZoom = function(value) {
        this.zoom = this.normalizeZoom(value);
        this.applyZoom();
    };

    HierarchyBoard.prototype.applyZoom = function() {
        var diagram = this.container.querySelector('[data-hierarchy-diagram]');
        if (diagram) diagram.style.zoom = String(this.zoom / 100);
        var output = this.container.querySelector('[data-organigram-zoom]');
        if (output) output.textContent = this.zoom + ' %';
        var zoomOut = this.container.querySelector('[data-action="zoom-out"]');
        var zoomIn = this.container.querySelector('[data-action="zoom-in"]');
        if (zoomOut) zoomOut.disabled = this.zoom <= 50;
        if (zoomIn) zoomIn.disabled = this.zoom >= 150;
        this.scheduleConnections();
    };

    HierarchyBoard.prototype.exportSnapshot = function() {
        var roleKeys = this.sortedRoleKeys();
        var nodes = this.diagramNodes(roleKeys);
        var levelByRole = {};
        this.levels(roleKeys).forEach(function(roles, level) {
            roles.forEach(function(roleKey) { levelByRole[roleKey] = level; });
        });
        var self = this;
        return {
            title: t('Filzmann-Organigramm'),
            nodes: nodes.map(function(node) {
                return {
                    id: node.id,
                    roleKey: node.roleKey,
                    label: self.roles[node.roleKey].label,
                    areaLabel: node.areaKey ? (self.areas[node.areaKey] ? self.areas[node.areaKey].label : node.areaKey) : null,
                    level: levelByRole[node.roleKey] || 0,
                };
            }),
            edges: this.diagramEdges(nodes),
        };
    };

    HierarchyBoard.prototype.onClick = function(event) {
        var edge = event.target instanceof Element ? event.target.closest('[data-edge-manager]') : null;
        if (edge) {
            var hit = edge.querySelector('.orgs-diagram-link-hit');
            if (hit && hit.focus) hit.focus();
            this.selectEdge(edge.dataset.edgeManager, edge.dataset.edgeTarget);
            return;
        }
        var button = event.target instanceof Element ? event.target.closest('button[data-action]') : null;
        if (!button) {
            this.clearSelectedEdge();
            return;
        }
        if (button.dataset.action === 'zoom-in') this.setZoom(this.zoom + 10);
        if (button.dataset.action === 'zoom-out') this.setZoom(this.zoom - 10);
        if (button.dataset.action === 'zoom-reset') this.setZoom(100);
        if (button.dataset.action === 'edit-role') {
            if (typeof this.onEditRole === 'function') this.onEditRole(button.dataset.roleKey || '');
        }
    };

    HierarchyBoard.prototype.onGlobalKeydown = function(event) {
        var target = event.target instanceof Element ? event.target : null;
        var editable = target && target.closest('input,textarea,select,[contenteditable="true"]');
        if (editable || !this.selectedEdge) return;
        if (event.key === 'Delete' || event.key === 'Backspace') {
            event.preventDefault();
            this.removeSelectedEdge();
        } else if (event.key === 'Escape') {
            this.clearSelectedEdge();
        }
    };

    HierarchyBoard.prototype.onKeydown = function(event) {
        var target = event.target instanceof Element ? event.target : null;
        if (!target || !target.closest('[data-organigram-viewport]')) return;
        var edge = target.closest('[data-edge-manager]');
        if (edge && (event.key === 'Delete' || event.key === 'Backspace')) {
            event.preventDefault();
            this.removeEdge(edge.dataset.edgeManager, edge.dataset.edgeTarget);
            return;
        }
        if (edge && (event.key === 'Enter' || event.key === ' ')) {
            event.preventDefault();
            this.selectEdge(edge.dataset.edgeManager, edge.dataset.edgeTarget);
            return;
        }
        if (event.key === 'Escape') {
            this.clearSelectedEdge();
            return;
        }
        // Titelleiste (Fenstergriff): Pfeiltasten verschieben die Karte um 20 px
        var titlebar = target.closest('[data-move-node]');
        if (titlebar) {
            var deltas = { ArrowLeft: [-20, 0], ArrowRight: [20, 0], ArrowUp: [0, -20], ArrowDown: [0, 20] };
            if (event.key in deltas) {
                event.preventDefault();
                this.moveNode(titlebar.dataset.moveNode, deltas[event.key][0], deltas[event.key][1]);
            }
            return;
        }
        var actions = { '+': 10, '=': 10, '-': -10 };
        if (event.key in actions) {
            event.preventDefault();
            this.setZoom(this.zoom + actions[event.key]);
        } else if (event.key === '0') {
            event.preventDefault();
            this.setZoom(100);
        }
    };

    HierarchyBoard.prototype.startPan = function(event) {
        var target = event.target instanceof Element ? event.target : null;
        var viewport = target ? target.closest('[data-organigram-viewport]') : null;
        if (!viewport || event.button !== 0 || (target && target.closest('button,a,input,select,textarea,[data-diagram-node],[data-edge-manager]'))) return;
        event.preventDefault();
        this.pan = {
            viewport: viewport,
            pointerId: event.pointerId,
            clientX: event.clientX,
            clientY: event.clientY,
            scrollLeft: viewport.scrollLeft,
            scrollTop: viewport.scrollTop,
        };
        viewport.classList.add('is-panning');
        if (viewport.setPointerCapture) viewport.setPointerCapture(event.pointerId);
    };

    HierarchyBoard.prototype.movePan = function(event) {
        if (!this.pan || event.pointerId !== this.pan.pointerId) return;
        event.preventDefault();
        this.pan.viewport.scrollLeft = this.pan.scrollLeft - (event.clientX - this.pan.clientX);
        this.pan.viewport.scrollTop = this.pan.scrollTop - (event.clientY - this.pan.clientY);
    };

    HierarchyBoard.prototype.finishPan = function(event) {
        if (!this.pan || event.pointerId !== this.pan.pointerId) return;
        if (this.pan.viewport.releasePointerCapture) this.pan.viewport.releasePointerCapture(event.pointerId);
        this.pan.viewport.classList.remove('is-panning');
        this.pan = null;
    };

    HierarchyBoard.prototype.render = function(message) {
        var self = this;
        // Scroll-Position des Viewports über das Neuzeichnen retten, damit die Grafik
        // nicht "zurückgesetzt" wirkt (z. B. nach dem Löschen einer Kante).
        var oldViewport = this.container.querySelector('[data-organigram-viewport]');
        var scrollLeft = oldViewport ? oldViewport.scrollLeft : 0;
        var scrollTop = oldViewport ? oldViewport.scrollTop : 0;
        var nodes = this.diagramNodes(this.sortedRoleKeys());
        var roleLevels = this.levels(this.sortedRoleKeys());
        var levelByRole = {};
        roleLevels.forEach(function(level, index) {
            level.forEach(function(roleKey) { levelByRole[roleKey] = index; });
        });
        var size = this.diagramSize();
        var board = this.container.querySelector('[data-hierarchy-board]');
        // Karten liegen frei positioniert auf der Canvas (left/top); die Hierarchie
        // ergibt sich ausschließlich aus den Kanten (Pfeile), nicht aus der Position.
        board.innerHTML =
            '<div class="orgs-organigram-toolbar" role="group" aria-label="' + esc(t('Organigrammansicht vergrößern oder verkleinern')) + '">' +
                '<button type="button" data-action="zoom-out" aria-label="' + esc(t('Organigramm verkleinern')) + '">−</button>' +
                '<button type="button" data-action="zoom-reset" aria-label="' + esc(t('Organigramm auf 100 Prozent zurücksetzen')) + '">100 %</button>' +
                '<button type="button" data-action="zoom-in" aria-label="' + esc(t('Organigramm vergrößern')) + '">+</button>' +
                '<output data-organigram-zoom aria-live="polite">' + this.zoom + ' %</output>' +
                '<span>' + esc(t('Freie Fläche ziehen oder scrollen. Tastatur: +, − und 0.')) + '</span>' +
            '</div>' +
            '<div class="orgs-organigram" data-organigram-viewport tabindex="0" aria-label="' + esc(t('Organigramm, verschiebbarer Ausschnitt mit frei positionierten Rollenkarten')) + '">' +
                '<div class="orgs-diagram" data-hierarchy-diagram style="width:' + size.width + 'px;height:' + size.height + 'px">' +
                    // Kein aria-hidden auf dem SVG: die Kanten-Hit-Pfade darin sind fokussierbar
                    // (tabindex=0, role=button) — aria-hidden auf einem Vorfahren fokussierter Elemente
                    // ist invalid und wird vom Browser geblockt. Sichtpfad/Marker bleiben aria-hidden.
                    '<svg class="orgs-diagram-links" data-hierarchy-svg><defs><marker id="orgs-arrowhead" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" orient="auto-start-reverse"><path d="M 0 0 L 10 5 L 0 10 z" aria-hidden="true"></path></marker></defs><g data-hierarchy-links></g></svg>' +
                    '<div class="orgs-diagram-nodes">' +
                        nodes.map(function(node) { return self.card(node, levelByRole[node.roleKey] || 0, self.positions[node.id] || { x: 0, y: 0 }); }).join('') +
                    '</div>' +
                '</div>' +
            '</div>';
        var feedback = this.container.querySelector('[data-hierarchy-feedback]');
        if (feedback) feedback.textContent = message || '';
        var newViewport = this.container.querySelector('[data-organigram-viewport]');
        if (newViewport) {
            newViewport.scrollLeft = scrollLeft;
            newViewport.scrollTop = scrollTop;
        }
        this.applyZoom();
    };

    /**
     * Visuelle Lesefolge der Rollen: zeilenweise von oben nach unten, innerhalb der
     * Zeile von links nach rechts — allein aus den Kartenpositionen. Pro Rolle zählt
     * das erste Vorkommen (bei bereichsbezogenen Rollen gibt es mehrere Karten).
     * Diese Folge wird als roleOrder[] an den Server gesendet und bestimmt die sortOrder.
     */
    HierarchyBoard.prototype.roleReadingOrder = function() {
        var result = [];
        var seen = new Set();
        this.sortedNodesByPosition().forEach(function(node) {
            if (!seen.has(node.roleKey)) {
                seen.add(node.roleKey);
                result.push(node.roleKey);
            }
        });
        return result;
    };

    HierarchyBoard.prototype.card = function(node, levelIndex, position) {
        var role = this.roles[node.roleKey];
        var area = node.areaKey ? this.areas[node.areaKey] : null;
        var areaLabel = area ? '<span class="orgs-card-area">' + esc(t('Bereich')) + ' ' + esc(area.label) + '</span>' : '';
        // Leitungsebene: Person(en) der Rolle bzw. des Bereichs auf der Karte;
        // Mehrfachbesetzung (Person in mehreren Leitungszuordnungen) markiert.
        var persons = role.staffBlock ? this.leadershipPersons(node) : null;
        var personLabel = '';
        if (persons && persons.length) {
            var names = persons.map(function(p) { return p.displayName || p.uid; });
            var multi = persons.some(function(p) { return this.isMultiAssigned(p.uid); }, this);
            personLabel = '<span class="orgs-card-person' + (multi ? ' is-multi' : '') + '"' +
                (multi ? ' title="' + esc(t('Diese Person hat mehrere Rollen bzw. Bereiche')) + '"' : '') +
                '>' + esc(names.join(', ')) + '</span>';
        }
        var label = role.label + (area ? ', ' + t('Bereich') + ' ' + area.label : '');
        // Die gesamte Karte ist Drag-Quelle für Verbindungen (data-connect-role auf der Karte,
        // damit ein Griff auf die Kartenfläche nicht zu einem Text-Selektions-Drag wird,
        // der nirgends andocken darf). Die Titelleiste oben ist eigene Drag-Quelle für die
        // freie 2D-Positionierung (wie der Fensterbalken eines Fensters) und wird in
        // startDrag vorrangig geprüft; fokussiert Fang sie Pfeiltasten zum Verschieben.
        return '<article class="orgs-card" draggable="true" data-connect-role="' + esc(node.roleKey) + '" data-manager-key="' + esc(node.roleKey) + '" data-diagram-node="' + esc(node.id) + '" data-diagram-level="' + levelIndex + '" style="left:' + position.x + 'px;top:' + position.y + 'px">' +
            '<button type="button" class="orgs-card-edit icon-rename" data-action="edit-role" data-role-key="' + esc(node.roleKey) + '" aria-label="' + esc(role.label + ' ' + t('bearbeiten')) + '" title="' + esc(role.label + ' ' + t('bearbeiten')) + '"></button>' +
            '<div class="orgs-card-titlebar" draggable="true" data-move-node="' + esc(node.id) + '" tabindex="0" role="button" aria-label="' + esc(label + ' ' + t('frei verschieben (ziehen oder Pfeiltasten)')) + '" title="' + esc(t('Karte frei verschieben')) + '"><span aria-hidden="true">⠿</span><strong>' + esc(role.label) + '</strong><code>' + esc(node.roleKey) + '</code></div>' +
            personLabel +
            areaLabel +
            '<div class="orgs-card-connect" draggable="true" data-connect-role="' + esc(node.roleKey) + '" role="button" tabindex="0" aria-label="' + esc(label + ' ' + t('Pfeil von dieser Rolle auf die Zielkarte ziehen')) + '" title="' + esc(t('Verbindung ziehen')) + '"><span aria-hidden="true">↘</span><span>' + esc(t('Verbindung ziehen')) + '</span></div>' +
        '</article>';
    };

    HierarchyBoard.prototype.diagramNodes = function(roleKeys) {
        var self = this;
        // Spiegelvertrag: OrganizationDefinition validiert genau diese Rollen- bzw. Rolle::Bereich-Knoten-IDs.
        var areas = Object.entries(this.areas).sort(function(a, b) { return Number(a[1].sortOrder) - Number(b[1].sortOrder); });
        return this.orderDiagramNodes(roleKeys.flatMap(function(roleKey) {
            var role = self.roles[roleKey];
            if (!role || !role.areaScoped || !areas.length) return [{ id: roleKey, roleKey: roleKey, areaKey: null }];
            return areas.map(function(pair) { return { id: roleKey + '::' + pair[0], roleKey: roleKey, areaKey: pair[0] }; });
        }));
    };

    HierarchyBoard.prototype.sortedRoleKeys = function() {
        return Object.entries(this.roles).sort(function(a, b) { return Number(a[1].sortOrder) - Number(b[1].sortOrder); }).map(function(pair) { return pair[0]; });
    };

    HierarchyBoard.prototype.orderDiagramNodes = function(nodes) {
        var configured = new Map(this.diagramOrder.map(function(id, index) { return [id, index]; }));
        var fallback = new Map(nodes.map(function(node, index) { return [node.id, index]; }));
        return nodes.slice().sort(function(a, b) {
            var aOrder = configured.has(a.id) ? configured.get(a.id) : configured.size + fallback.get(a.id);
            var bOrder = configured.has(b.id) ? configured.get(b.id) : configured.size + fallback.get(b.id);
            return aOrder - bOrder;
        });
    };

    HierarchyBoard.prototype.diagramEdges = function(nodes) {
        var nodesByRole = this.nodesByRole(nodes);
        var result = [];
        Object.entries(this.hierarchy).forEach(function(pair) {
            var manager = pair[0];
            pair[1].forEach(function(target) {
                (nodesByRole.get(manager) || []).forEach(function(source) {
                    (nodesByRole.get(target) || []).forEach(function(destination) {
                        if (source.areaKey && destination.areaKey && source.areaKey !== destination.areaKey) return;
                        result.push({ source: source.id, destination: destination.id });
                    });
                });
            });
        });
        return result;
    };

    HierarchyBoard.prototype.nodesByRole = function(nodes) {
        var result = new Map();
        nodes.forEach(function(node) {
            result.set(node.roleKey, (result.get(node.roleKey) || []).concat([node]));
        });
        return result;
    };

    HierarchyBoard.prototype.scheduleConnections = function() {
        var self = this;
        if (this.connectionFrame !== null && typeof window.cancelAnimationFrame === 'function') window.cancelAnimationFrame(this.connectionFrame);
        if (typeof window.requestAnimationFrame !== 'function') return this.drawConnections();
        this.connectionFrame = window.requestAnimationFrame(function() { self.connectionFrame = null; self.drawConnections(); });
    };

    HierarchyBoard.prototype.drawConnections = function() {
        var diagram = this.container.querySelector('[data-hierarchy-diagram]');
        var svg = diagram ? diagram.querySelector('[data-hierarchy-svg]') : null;
        var links = svg ? svg.querySelector('[data-hierarchy-links]') : null;
        if (!diagram || !svg || !links) return;
        links.replaceChildren();
        var bounds = diagram.getBoundingClientRect();
        var scale = this.zoom / 100;
        var width = Math.max(diagram.scrollWidth, diagram.clientWidth, bounds.width / scale);
        var height = Math.max(diagram.scrollHeight, diagram.clientHeight, bounds.height / scale);
        svg.setAttribute('width', String(width));
        svg.setAttribute('height', String(height));
        svg.setAttribute('viewBox', '0 0 ' + width + ' ' + height);
        var cards = new Map(Array.prototype.map.call(diagram.querySelectorAll('[data-diagram-node]'), function(card) { return [card.dataset.diagramNode, card]; }));
        var self = this;
        var svgNS = 'http://www.w3.org/2000/svg';
        this.diagramEdges(this.diagramNodes(this.sortedRoleKeys())).forEach(function(edge) {
            var source = cards.get(edge.source);
            var destination = cards.get(edge.destination);
            if (!source || !destination) return;
            var from = source.getBoundingClientRect();
            var to = destination.getBoundingClientRect();
            var fromX = (from.left - bounds.left + from.width / 2) / scale;
            var fromY = (from.bottom - bounds.top) / scale;
            var toX = (to.left - bounds.left + to.width / 2) / scale;
            var toY = (to.top - bounds.top) / scale - 4;
            var middleY = fromY + Math.max(20, (toY - fromY) / 2);
            var d = 'M ' + fromX + ' ' + fromY + ' C ' + fromX + ' ' + middleY + ', ' + toX + ' ' + middleY + ', ' + toX + ' ' + toY;
            var managerKey = String(edge.source).split('::')[0];
            var targetKey = String(edge.destination).split('::')[0];
            var managerLabel = (self.roles[managerKey] && self.roles[managerKey].label) || managerKey;
            var targetLabel = (self.roles[targetKey] && self.roles[targetKey].label) || targetKey;
            var group = document.createElementNS(svgNS, 'g');
            group.setAttribute('class', 'orgs-diagram-edge' + (self.isSelectedEdge(managerKey, targetKey) ? ' is-selected' : ''));
            group.setAttribute('data-edge-manager', managerKey);
            group.setAttribute('data-edge-target', targetKey);
            // Breite unsichtbare Hit-Fläche: Pfeil per Klick/Tastatur markier- und löschbar.
            var hit = document.createElementNS(svgNS, 'path');
            hit.setAttribute('d', d);
            hit.setAttribute('class', 'orgs-diagram-link-hit');
            hit.setAttribute('tabindex', '0');
            hit.setAttribute('role', 'button');
            hit.setAttribute('aria-label', t('Verbindung') + ' ' + managerLabel + ' → ' + targetLabel + ' ' + t('auswählen, Entf löscht'));
            var path = document.createElementNS(svgNS, 'path');
            path.setAttribute('d', d);
            path.setAttribute('class', 'orgs-diagram-link');
            path.setAttribute('aria-hidden', 'true');
            path.setAttribute('marker-end', 'url(#orgs-arrowhead)');
            group.append(hit);
            group.append(path);
            links.append(group);
        });
    };

    HierarchyBoard.prototype.levels = function(roleKeys) {
        var levels = {};
        roleKeys.forEach(function(key) { levels[key] = 0; });
        Object.entries(this.hierarchy).forEach(function(pair) {
            pair[1].forEach(function(target) {
                if (pair[0] in levels && target in levels) levels[target] = Math.max(levels[target], levels[pair[0]] + 1);
            });
        });
        var result = [];
        roleKeys.forEach(function(key) {
            (result[levels[key]] = result[levels[key]] || []).push(key);
        });
        return result.filter(Boolean);
    };

    HierarchyBoard.prototype.addEdge = function(manager, target) {
        if (!this.roles[manager] || !this.roles[target]) return this.render(t('Bitte wähle zwei gültige Rollen.'));
        if (manager === target) return this.render(t('Eine Rolle kann sich nicht selbst unterstellt sein.'));
        if ((this.hierarchy[manager] || []).indexOf(target) !== -1) return this.render(t('Diese direkte Unterstellung besteht bereits.'));
        if (this.reaches(target, manager)) return this.render(t('Diese Verbindung würde einen Hierarchiezyklus erzeugen.'));
        this.hierarchy[manager] = (this.hierarchy[manager] || []).concat([target]);
        this.render(this.roles[target].label + ' ' + t('ist jetzt') + ' ' + this.roles[manager].label + ' ' + t('direkt unterstellt.'));
        this.onChange();
    };

    HierarchyBoard.prototype.removeEdge = function(manager, target) {
        this.hierarchy[manager] = (this.hierarchy[manager] || []).filter(function(key) { return key !== target; });
        if (!this.hierarchy[manager].length) delete this.hierarchy[manager];
        if (this.selectedEdge && this.selectedEdge.manager === manager && this.selectedEdge.target === target) {
            this.selectedEdge = null;
        }
        this.render(t('Direkte Unterstellung entfernt.'));
        this.onChange();
    };

    /* Pfeile markieren und löschen: Klick/Tastatur auf der Kante wählt sie aus,
       Entf/Rücktaste löscht sie (die frühere Button-Leiste entfällt). */
    HierarchyBoard.prototype.isSelectedEdge = function(manager, target) {
        return !!this.selectedEdge && this.selectedEdge.manager === manager && this.selectedEdge.target === target;
    };

    HierarchyBoard.prototype.selectEdge = function(manager, target) {
        this.selectedEdge = { manager: manager, target: target };
        this.scheduleConnections();
        var managerLabel = (this.roles[manager] && this.roles[manager].label) || manager;
        var targetLabel = (this.roles[target] && this.roles[target].label) || target;
        var feedback = this.container.querySelector('[data-hierarchy-feedback]');
        if (feedback) feedback.textContent = t('Verbindung ausgewählt:') + ' ' + managerLabel + ' → ' + targetLabel + ' (' + t('Entf löscht') + ')';
    };

    HierarchyBoard.prototype.clearSelectedEdge = function() {
        if (!this.selectedEdge) return;
        this.selectedEdge = null;
        this.scheduleConnections();
    };

    HierarchyBoard.prototype.removeSelectedEdge = function() {
        if (!this.selectedEdge) return;
        var edge = this.selectedEdge;
        this.selectedEdge = null;
        this.removeEdge(edge.manager, edge.target);
    };

    HierarchyBoard.prototype.reaches = function(start, goal, visited) {
        visited = visited || new Set();
        if (start === goal) return true;
        if (visited.has(start)) return false;
        visited.add(start);
        var self = this;
        return (this.hierarchy[start] || []).some(function(target) { return self.reaches(target, goal, visited); });
    };

    HierarchyBoard.prototype.startDrag = function(event) {
        // Zuggriff zuerst: freie 2D-Positionierung der Karte (Move), nicht Verbindung.
        var moveSource = event.target instanceof Element ? event.target.closest('[data-move-node]') : null;
        if (moveSource && event.dataTransfer) {
            this.draggedNode = { id: moveSource.dataset.moveNode };
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', 'move:' + this.draggedNode.id);
            moveSource.classList.add('is-move-dragging');
            return;
        }
        var source = event.target instanceof Element ? event.target.closest('[data-connect-role]') : null;
        if (!source || !event.dataTransfer) return;
        this.draggedRole = source.dataset.connectRole;
        event.dataTransfer.effectAllowed = 'link';
        event.dataTransfer.setData('text/plain', this.draggedRole);
        source.classList.add('is-dragging');
    };

    HierarchyBoard.prototype.overTarget = function(event) {
        var target = event.target instanceof Element ? event.target.closest('[data-manager-key]') : null;
        if (this.draggedNode) {
            // Freies Verschieben: Loslassen ist überall auf der Canvas erlaubt.
            var diagram = event.target instanceof Element ? event.target.closest('[data-hierarchy-diagram]') : null;
            if (!diagram) return;
            event.preventDefault();
            if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
            return;
        }
        if (!this.draggedRole) return;
        // Über dem Diagramm immer "link" erlauben (kein Stoppschild auf freier Fläche
        // oder auf Pfeilen); nur die eigene Karte zeigt weiterhin "nicht erlaubt".
        var inDiagram = event.target instanceof Element ? event.target.closest('[data-hierarchy-diagram]') : null;
        if (!inDiagram) return;
        if (target && target.dataset.managerKey === this.draggedRole) return;
        event.preventDefault();
        if (event.dataTransfer) event.dataTransfer.dropEffect = 'link';
        if (target) target.classList.add('is-drag-over');
    };

    HierarchyBoard.prototype.dropRole = function(event) {
        var target = event.target instanceof Element ? event.target.closest('[data-manager-key]') : null;
        if (this.draggedNode) {
            var nodeId = this.draggedNode.id;
            var position = this.dropPosition(event);
            this.clearDrag();
            if (!position) return;
            event.preventDefault();
            this.moveNodeTo(nodeId, position.x, position.y);
            return;
        }
        if (!target) return;
        event.preventDefault();
        var role = (event.dataTransfer && event.dataTransfer.getData('text/plain')) || this.draggedRole;
        this.clearDrag();
        // Richtung: Von der Connect-Zone der gezogenen Karte zur Zielkarte —
        // die gezogene Rolle wird zur Leitung, die Zielkarte direkt unterstellt.
        this.addEdge(role, target.dataset.managerKey);
    };

    HierarchyBoard.prototype.endDrag = function(event) {
        // Nur wenn kein drop gefeuert ist (dann ist der Drag-Zustand schon geleert):
        // Beim Verbindungs-Drag die Zielkarte über die Loslass-Position ermitteln und
        // Kante anlegen; beim Move-Drag die Position aus den Loslass-Koordinaten setzen.
        if (this.draggedNode && typeof event.clientX === 'number') {
            var position = this.dropPosition(event);
            var nodeId = this.draggedNode.id;
            this.clearDrag();
            if (position) this.moveNodeTo(nodeId, position.x, position.y);
            return;
        }
        if (this.draggedRole && typeof event.clientX === 'number' && typeof document.elementFromPoint === 'function') {
            var under = document.elementFromPoint(event.clientX, event.clientY);
            var target = under && under.closest ? under.closest('[data-manager-key]') : null;
            if (target && target.dataset.managerKey !== this.draggedRole) {
                this.addEdge(this.draggedRole, target.dataset.managerKey);
            }
        }
        this.clearDrag();
    };

    HierarchyBoard.prototype.clearDrag = function() {
        this.draggedRole = '';
        this.draggedNode = null;
        var dragging = this.container.querySelectorAll('.is-dragging,.is-drag-over,.is-move-dragging');
        Array.prototype.forEach.call(dragging, function(element) {
            element.classList.remove('is-dragging', 'is-drag-over', 'is-move-dragging');
        });
    };

    HierarchyBoard.prototype.leaveTarget = function(event) {
        var target = event.target instanceof Element ? event.target.closest('[data-manager-key]') : null;
        if (target) target.classList.remove('is-drag-over');
    };

    app.HierarchyBoard = HierarchyBoard;

    /* ------------------------------------------------------------------ */
    /* Exporter: Draw.io (mxfile), PNG und PDF — rein clientseitig          */
    /* ------------------------------------------------------------------ */

    function xmlEscape(value) {
        return String(value == null ? '' : value)
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&apos;');
    }

    function pdfNumber(value) { return Number(value.toFixed(3)).toString(); }

    var winAnsi = new Map([
        [0x20ac, 128], [0x201a, 130], [0x201e, 132], [0x2026, 133], [0x2018, 145],
        [0x2019, 146], [0x201c, 147], [0x201d, 148], [0x2022, 149], [0x2013, 150], [0x2014, 151],
    ]);

    function pdfText(value) {
        return Array.from(String(value == null ? '' : value)).map(function(character) {
            var codePoint = character.codePointAt(0);
            if (character === '\\' || character === '(' || character === ')') return '\\' + character;
            if (codePoint >= 32 && codePoint <= 126) return character;
            var encoded = codePoint >= 160 && codePoint <= 255 ? codePoint : winAnsi.get(codePoint);
            return encoded === undefined ? '?' : '\\' + encoded.toString(8).padStart(3, '0');
        }).join('');
    }

    /**
     * Zweck: Exportiert den aktuell sichtbaren Organigrammstand ohne Serverablage oder externe Dienste.
     */
    function OrganizationExporter(container, board) {
        this.container = container;
        this.board = board;
        var self = this;
        container.addEventListener('click', function(event) { self.onClick(event); });
    }

    OrganizationExporter.prototype.markup = function() {
        return '<div class="orgs-export" role="group" aria-label="' + esc(t('Organigramm exportieren')) + '">' +
            '<strong>' + esc(t('Organigramm exportieren')) + '</strong>' +
            '<div class="orgs-export-actions">' +
                '<button type="button" data-action="export-drawio">Draw.io</button>' +
                '<button type="button" data-action="export-png">PNG</button>' +
                '<button type="button" data-action="export-pdf">PDF</button>' +
            '</div>' +
            '<span class="orgs-export-help">' + esc(t('Exportiert wird der aktuell sichtbare Stand. Alle Formate werden direkt als Datei heruntergeladen.')) + '</span>' +
            '<p class="orgs-feedback" data-organization-export-feedback role="status" aria-live="polite"></p>' +
        '</div>';
    };

    OrganizationExporter.prototype.onClick = function(event) {
        var self = this;
        var button = event.target instanceof Element ? event.target.closest('button[data-action^="export-"]') : null;
        if (!button) return;
        var snapshot = this.board.exportSnapshot();
        if (!snapshot.nodes.length) return this.feedback(t('Das Organigramm enthält keine exportierbaren Karten.'));
        var layout = this.layout(snapshot);
        button.disabled = true;
        Promise.resolve().then(function() {
            if (button.dataset.action === 'export-drawio') self.downloadBlob(new Blob([self.toDrawio(layout)], { type: 'application/vnd.jgraph.mxfile' }), 'flz-organigramm.drawio');
            if (button.dataset.action === 'export-png') return self.exportPng(layout);
            if (button.dataset.action === 'export-pdf') self.downloadBlob(new Blob([self.toPdf(layout)], { type: 'application/pdf' }), 'flz-organigramm.pdf');
        }).then(function() {
            self.feedback(t('Das Organigramm wurde exportiert.'));
        }).catch(function(error) {
            self.feedback(error instanceof Error ? error.message : t('Das Organigramm konnte nicht exportiert werden.'));
        }).finally(function() {
            button.disabled = false;
        });
    };

    OrganizationExporter.prototype.feedback = function(message) {
        var target = this.container.querySelector('[data-organization-export-feedback]');
        if (target) target.textContent = message;
    };

    OrganizationExporter.prototype.layout = function(snapshot) {
        var nodeWidth = 260;
        var nodeHeight = 120;
        var levelGap = 100;
        var sideGap = 80;
        var levels = new Map();
        snapshot.nodes.forEach(function(node) {
            levels.set(node.level, (levels.get(node.level) || []).concat([node]));
        });
        var orderedLevels = Array.from(levels.entries()).sort(function(a, b) { return a[0] - b[0]; });
        var maxCount = Math.max.apply(null, [1].concat(orderedLevels.map(function(entry) { return entry[1].length; })));
        var width = Math.max(640, maxCount * nodeWidth + (maxCount + 1) * sideGap);
        var nodes = [];
        orderedLevels.forEach(function(entry, levelIndex) {
            var levelNodes = entry[1];
            var spacing = (width - levelNodes.length * nodeWidth) / (levelNodes.length + 1);
            levelNodes.forEach(function(node, index) {
                nodes.push(Object.assign({}, node, {
                    x: spacing + index * (nodeWidth + spacing),
                    y: 50 + levelIndex * (nodeHeight + levelGap),
                    width: nodeWidth,
                    height: nodeHeight,
                }));
            });
        });
        var height = 90 + orderedLevels.length * nodeHeight + Math.max(0, orderedLevels.length - 1) * levelGap;
        return { title: snapshot.title, width: width, height: height, nodes: nodes, edges: snapshot.edges };
    };

    OrganizationExporter.prototype.nodeLines = function(node) {
        return [node.label, node.areaLabel ? t('Bereich') + ' ' + node.areaLabel : null].filter(Boolean);
    };

    OrganizationExporter.prototype.textWidth = function(value, fontSize, bold) {
        bold = bold || false;
        return Array.from(String(value == null ? '' : value)).reduce(function(width, character) {
            if (character === ' ') return width + 0.28;
            if (/[ilI.,'!:;]/u.test(character)) return width + 0.28;
            if (/[mwMW@%&]/u.test(character)) return width + 0.9;
            if (/[A-ZÄÖÜ]/u.test(character)) return width + 0.7;
            if (/[0-9]/u.test(character)) return width + 0.56;
            return width + 0.57;
        }, 0) * fontSize * (bold ? 1.04 : 1);
    };

    OrganizationExporter.prototype.wrapText = function(value, maxWidth, fontSize, bold) {
        var lines = [];
        var current = '';
        var words = String(value == null ? '' : value).trim().split(/\s+/u).filter(Boolean);
        var self = this;
        words.forEach(function(word) {
            var candidate = current ? current + ' ' + word : word;
            if (self.textWidth(candidate, fontSize, bold) <= maxWidth) {
                current = candidate;
                return;
            }
            if (current) lines.push(current);
            current = '';
            if (self.textWidth(word, fontSize, bold) <= maxWidth) {
                current = word;
                return;
            }
            Array.from(word).forEach(function(character) {
                if (current && self.textWidth(current + character, fontSize, bold) > maxWidth) {
                    lines.push(current);
                    current = character;
                } else {
                    current += character;
                }
            });
        });
        if (current) lines.push(current);
        return lines.length ? lines : [''];
    };

    OrganizationExporter.prototype.nodeTextLayout = function(node) {
        var maxWidth = node.width - 28;
        var topPadding = 18;
        var bottomPadding = 8;
        var self = this;
        for (var fontSize = 16; fontSize >= 8; fontSize -= 1) {
            var lineHeight = fontSize * 1.25;
            var lines = this.nodeLines(node).flatMap(function(value, sourceIndex) {
                return self.wrapText(value, maxWidth, fontSize, sourceIndex === 0).map(function(text) { return { text: text, bold: sourceIndex === 0 }; });
            });
            var result = {
                fontSize: fontSize,
                lines: lines.map(function(line, index) { return Object.assign({}, line, { baseline: topPadding + fontSize + index * lineHeight }); }),
            };
            var last = result.lines[result.lines.length - 1];
            if (!last || last.baseline + fontSize * 0.25 <= node.height - bottomPadding) return result;
        }
        return result;
    };

    OrganizationExporter.prototype.toDrawio = function(layout) {
        var ids = new Map(layout.nodes.map(function(node, index) { return [node.id, 'node-' + (index + 1)]; }));
        var vertices = layout.nodes.map(function(node) {
            var value = this.nodeLines(node).map(xmlEscape).join('&#xa;');
            return '<mxCell id="' + ids.get(node.id) + '" value="' + value + '" style="rounded=1;whiteSpace=wrap;html=0;strokeWidth=2;fillColor=#ffffff;strokeColor=#8c8c8c;fontFamily=Arial;" vertex="1" parent="1"><mxGeometry x="' + Math.round(node.x) + '" y="' + Math.round(node.y) + '" width="' + node.width + '" height="' + node.height + '" as="geometry"/></mxCell>';
        }, this).join('');
        var edges = layout.edges.map(function(edge, index) {
            var source = ids.get(edge.source);
            var target = ids.get(edge.destination);
            if (!source || !target) return '';
            return '<mxCell id="edge-' + (index + 1) + '" style="edgeStyle=orthogonalEdgeStyle;rounded=0;orthogonalLoop=1;jettySize=auto;html=0;strokeWidth=2;endArrow=block;" edge="1" parent="1" source="' + source + '" target="' + target + '"><mxGeometry relative="1" as="geometry"/></mxCell>';
        }).join('');
        return '<?xml version="1.0" encoding="UTF-8"?><mxfile host="app.diagrams.net" compressed="false"><diagram id="flz-organigramm" name="Organigramm"><mxGraphModel dx="' + layout.width + '" dy="' + layout.height + '" grid="1" gridSize="10" guides="1" tooltips="1" connect="1" arrows="1" fold="1" page="1" pageScale="1" pageWidth="' + layout.width + '" pageHeight="' + layout.height + '"><root><mxCell id="0"/><mxCell id="1" parent="0"/>' + vertices + edges + '</root></mxGraphModel></diagram></mxfile>';
    };

    OrganizationExporter.prototype.toSvg = function(layout) {
        var nodes = new Map(layout.nodes.map(function(node) { return [node.id, node]; }));
        var edges = layout.edges.map(function(edge) {
            var source = nodes.get(edge.source);
            var target = nodes.get(edge.destination);
            if (!source || !target) return '';
            var fromX = source.x + source.width / 2;
            var fromY = source.y + source.height;
            var toX = target.x + target.width / 2;
            var toY = target.y;
            var middleY = fromY + Math.max(20, (toY - fromY) / 2);
            return '<path d="M ' + fromX + ' ' + fromY + ' C ' + fromX + ' ' + middleY + ', ' + toX + ' ' + middleY + ', ' + toX + ' ' + (toY - 4) + '" fill="none" stroke="#00679e" stroke-width="2.5" marker-end="url(#arrow)"/>';
        }).join('');
        var clips = layout.nodes.map(function(node, index) {
            return '<clipPath id="node-clip-' + index + '"><rect x="' + (node.x + 8) + '" y="' + (node.y + 8) + '" width="' + (node.width - 16) + '" height="' + (node.height - 16) + '"/></clipPath>';
        }).join('');
        var self = this;
        var cards = layout.nodes.map(function(node, index) {
            var textLayout = self.nodeTextLayout(node);
            var text = textLayout.lines.map(function(line) {
                return '<tspan x="' + (node.x + 14) + '" y="' + (node.y + line.baseline) + '"' + (line.bold ? ' font-weight="700"' : '') + '>' + xmlEscape(line.text) + '</tspan>';
            }).join('');
            return '<g><rect x="' + node.x + '" y="' + node.y + '" width="' + node.width + '" height="' + node.height + '" rx="7" fill="#ffffff" stroke="#8c8c8c" stroke-width="2"/><text clip-path="url(#node-clip-' + index + ')" fill="#1f1f1f" font-family="Arial, sans-serif" font-size="' + textLayout.fontSize + '">' + text + '</text></g>';
        }).join('');
        return '<svg xmlns="http://www.w3.org/2000/svg" width="' + layout.width + '" height="' + layout.height + '" viewBox="0 0 ' + layout.width + ' ' + layout.height + '" role="img" aria-label="' + xmlEscape(layout.title) + '"><rect width="100%" height="100%" fill="#ffffff"/><defs><marker id="arrow" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" orient="auto"><path d="M 0 0 L 10 5 L 0 10 z" fill="#00679e"/></marker>' + clips + '</defs><text x="24" y="30" fill="#1f1f1f" font-family="Arial, sans-serif" font-size="20" font-weight="700">' + xmlEscape(layout.title) + '</text>' + edges + cards + '</svg>';
    };

    OrganizationExporter.prototype.toPdf = function(layout) {
        var margin = 28;
        var preferredScale = 0.75;
        var pageWidth = Math.min(14400, Math.max(841.89, layout.width * preferredScale + margin * 2));
        var pageHeight = Math.min(14400, Math.max(595.28, layout.height * preferredScale + margin * 2));
        var scale = Math.min(preferredScale, (pageWidth - margin * 2) / layout.width, (pageHeight - margin * 2) / layout.height);
        var offsetX = (pageWidth - layout.width * scale) / 2;
        var offsetY = (pageHeight - layout.height * scale) / 2;
        function x(value) { return offsetX + value * scale; }
        function y(value) { return pageHeight - offsetY - value * scale; }
        var nodes = new Map(layout.nodes.map(function(node) { return [node.id, node]; }));
        var commands = ['1 1 1 rg', '0 0 ' + pdfNumber(pageWidth) + ' ' + pdfNumber(pageHeight) + ' re f'];
        var self = this;

        commands.push('0 0.404 0.62 RG', '0 0.404 0.62 rg', pdfNumber(Math.max(0.5, 2.5 * scale)) + ' w');
        layout.edges.forEach(function(edge) {
            var source = nodes.get(edge.source);
            var target = nodes.get(edge.destination);
            if (!source || !target) return;
            var fromX = source.x + source.width / 2;
            var fromY = source.y + source.height;
            var toX = target.x + target.width / 2;
            var toY = target.y - 4;
            var middleY = fromY + Math.max(20, (toY - fromY) / 2);
            commands.push(pdfNumber(x(fromX)) + ' ' + pdfNumber(y(fromY)) + ' m ' + pdfNumber(x(fromX)) + ' ' + pdfNumber(y(middleY)) + ' ' + pdfNumber(x(toX)) + ' ' + pdfNumber(y(middleY)) + ' ' + pdfNumber(x(toX)) + ' ' + pdfNumber(y(toY)) + ' c S');
            commands.push(pdfNumber(x(toX)) + ' ' + pdfNumber(y(toY)) + ' m ' + pdfNumber(x(toX - 5)) + ' ' + pdfNumber(y(toY - 10)) + ' l ' + pdfNumber(x(toX + 5)) + ' ' + pdfNumber(y(toY - 10)) + ' l h f');
        });

        layout.nodes.forEach(function(node) {
            commands.push('1 1 1 rg', '0.55 0.55 0.55 RG', pdfNumber(Math.max(0.5, 2 * scale)) + ' w');
            commands.push(pdfNumber(x(node.x)) + ' ' + pdfNumber(y(node.y + node.height)) + ' ' + pdfNumber(node.width * scale) + ' ' + pdfNumber(node.height * scale) + ' re B');
            var textLayout = self.nodeTextLayout(node);
            commands.push('q ' + pdfNumber(x(node.x + 8)) + ' ' + pdfNumber(y(node.y + node.height - 8)) + ' ' + pdfNumber((node.width - 16) * scale) + ' ' + pdfNumber((node.height - 16) * scale) + ' re W n');
            textLayout.lines.forEach(function(line) {
                var font = line.bold ? 'F2' : 'F1';
                commands.push('0.12 0.12 0.12 rg', 'BT /' + font + ' ' + pdfNumber(textLayout.fontSize * scale) + ' Tf 1 0 0 1 ' + pdfNumber(x(node.x + 14)) + ' ' + pdfNumber(y(node.y + line.baseline)) + ' Tm (' + pdfText(line.text) + ') Tj ET');
            });
            commands.push('Q');
        });

        commands.push('0.12 0.12 0.12 rg BT /F2 ' + pdfNumber(20 * scale) + ' Tf 1 0 0 1 ' + pdfNumber(x(24)) + ' ' + pdfNumber(y(30)) + ' Tm (' + pdfText(layout.title) + ') Tj ET');

        var content = commands.join('\n') + '\n';
        var objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' + pdfNumber(pageWidth) + ' ' + pdfNumber(pageHeight) + '] /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> /Contents 4 0 R >>',
            '<< /Length ' + content.length + ' >>\nstream\n' + content + 'endstream',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        var pdf = '%PDF-1.4\n';
        var offsets = [0];
        objects.forEach(function(object, index) {
            offsets.push(pdf.length);
            pdf += (index + 1) + ' 0 obj\n' + object + '\nendobj\n';
        });
        var xrefOffset = pdf.length;
        pdf += 'xref\n0 ' + (objects.length + 1) + '\n0000000000 65535 f \n';
        offsets.slice(1).forEach(function(offset) { pdf += String(offset).padStart(10, '0') + ' 00000 n \n'; });
        pdf += 'trailer\n<< /Size ' + (objects.length + 1) + ' /Root 1 0 R >>\nstartxref\n' + xrefOffset + '\n%%EOF\n';
        return pdf;
    };

    OrganizationExporter.prototype.exportPng = function(layout) {
        var self = this;
        var svgUrl = URL.createObjectURL(new Blob([this.toSvg(layout)], { type: 'image/svg+xml;charset=utf-8' }));
        var image;
        return new Promise(function(resolve, reject) {
            image = new Image();
            image.addEventListener('load', resolve, { once: true });
            image.addEventListener('error', function() { reject(new Error(t('Die PNG-Vorschau konnte nicht erzeugt werden.'))); }, { once: true });
            image.src = svgUrl;
        }).then(function() {
            var scale = Math.min(2, 16000 / layout.width, 16000 / layout.height);
            var canvas = document.createElement('canvas');
            canvas.width = Math.round(layout.width * scale);
            canvas.height = Math.round(layout.height * scale);
            var context = canvas.getContext('2d');
            if (!context) throw new Error(t('Der Browser unterstützt den PNG-Export nicht.'));
            context.fillStyle = '#ffffff';
            context.fillRect(0, 0, canvas.width, canvas.height);
            context.drawImage(image, 0, 0, canvas.width, canvas.height);
            return new Promise(function(resolve, reject) {
                canvas.toBlob(function(blob) { blob ? resolve(blob) : reject(new Error(t('Die PNG-Datei konnte nicht erzeugt werden.'))); }, 'image/png');
            });
        }).then(function(png) {
            self.downloadBlob(png, 'flz-organigramm.png');
        }).finally(function() {
            URL.revokeObjectURL(svgUrl);
        });
    };

    OrganizationExporter.prototype.downloadBlob = function(blob, filename) {
        var url = URL.createObjectURL(blob);
        var link = document.createElement('a');
        link.href = url;
        link.download = filename;
        document.body.append(link);
        link.click();
        link.remove();
        window.setTimeout(function() { URL.revokeObjectURL(url); }, 0);
    };

    app.OrganizationExporter = OrganizationExporter;

    /* ------------------------------------------------------------------ */
    /* Struktur-Editor: Bereiche, Teams, Hierarchie-Board, Autosave       */
    /* ------------------------------------------------------------------ */

    function listParam(value) {
        return Array.from(new Set(String(value || '').split(',').map(function(item) { return item.trim(); }).filter(Boolean)));
    }

    /**
     * Zweck: Bearbeitet Bereiche und Organisationsteams und bettet das
     * Hierarchie-Board ein. Änderungen werden debounced per Autosave an den
     * Admin-Endpunkt gesendet; der Server validiert den gesamten Payload erneut.
     */
    function StructureEditor(root, data) {
        this.root = root;
        this.saveUrl = root.dataset.saveUrl || '';
        this.definition = clone(data);
        this.urls = data.urls || {};
        this.groupOptions = data.groupOptions || [];
        this.groupDisplayNames = data.groupDisplayNames || {};
        this.usedRoleKeys = data.usedRoleKeys || {};
        this.leadership = data.leadership && data.leadership.roles ? data.leadership : { roles: {}, multiPersons: [] };
        this.sortDrag = null;
        this.saveTimer = null;
        this.overlay = null;
        this.overlayRoleKey = '';
        this.board = new HierarchyBoard(root, this.onBoardChange.bind(this));
        this.exporter = new OrganizationExporter(root, this.board);
        var self = this;
        this.board.onEditRole = function(roleKey) { self.openRoleOverlay(roleKey); };
        root.addEventListener('click', function(event) { self.onClick(event); });
        root.addEventListener('input', function(event) { self.onInput(event); });
        root.addEventListener('dragstart', function(event) { self.startSort(event); });
        root.addEventListener('dragover', function(event) { self.overSort(event); });
        root.addEventListener('drop', function(event) { self.dropSort(event); });
        root.addEventListener('dragend', function() { self.clearSort(); });
        this.render();
    }

    StructureEditor.prototype.onBoardChange = function() {
        this.scheduleSave();
    };

    StructureEditor.prototype.onClick = function(event) {
        var button = event.target instanceof Element ? event.target.closest('button[data-action]') : null;
        if (!button) return;
        if (button.dataset.action === 'add-team') this.addTeam();
        if (button.dataset.action === 'add-role') this.addRole();
        if (button.dataset.action === 'remove-team') {
            var card = button.closest('[data-organization-team]');
            if (card) card.remove();
            this.scheduleSave();
        }
        if (button.dataset.action === 'toggle-card') this.toggleCard(button);
        if (button.dataset.action === 'move-up') this.moveSortRow(button, -1);
        if (button.dataset.action === 'move-down') this.moveSortRow(button, 1);
    };

    StructureEditor.prototype.onInput = function(event) {
        var input = event.target instanceof Element ? event.target : null;
        if (!input) return;
        var areaCard = input.closest('[data-area-key]');
        if (areaCard && input.matches('[data-field="label"],[data-field="groupId"]')) {
            this.definition.areas[areaCard.dataset.areaKey][input.dataset.field] = input.value;
            if (input.dataset.field === 'label') {
                var labelOut = areaCard.querySelector('[data-card-label]');
                if (labelOut) labelOut.textContent = input.value || areaCard.dataset.areaKey;
            }
            this.refreshBoard();
            this.scheduleSave();
            return;
        }
        var teamCard = input.closest('[data-organization-team]');
        if (teamCard && input.matches('[data-field="label"]')) {
            var labelOut = teamCard.querySelector('[data-card-label]');
            if (labelOut) labelOut.textContent = input.value || t('Unbenannte Teamansicht');
            this.scheduleSave();
            return;
        }
        if (teamCard && input.matches('[data-field="id"]')) {
            var keyOut = teamCard.querySelector('[data-card-key]');
            if (keyOut) keyOut.textContent = input.value || 'ohne-id';
            this.scheduleSave();
            return;
        }
        if (input.matches('[data-field="sortOrder"]') || (teamCard && input.matches('[data-field="roles"],[data-field="areas"]'))) {
            this.scheduleSave();
        }
    };

    StructureEditor.prototype.render = function() {
        var self = this;
        var data = this.definition;
        var roles = Object.entries(data.roles).sort(function(a, b) { return Number(a[1].sortOrder) - Number(b[1].sortOrder); });
        var areas = Object.entries(data.areas).sort(function(a, b) { return Number(a[1].sortOrder) - Number(b[1].sortOrder); });
        var hierarchyHtml =
            '<p class="hint">' + esc(t('Ziehe eine unterstellte Rolle am Rollengriff auf die Karte ihrer Leitung. Karten lassen sich am Zuggriff frei auf der Fläche verschieben; die Hierarchie ergibt sich allein aus den Verbindungen. Verbindungen zwischen Bereichsrollen gelten automatisch in jedem jeweils gleichen Bereich.')) + '</p>' +
            '<div class="orgs-hierarchy-toolbar">' +
                '<button type="button" data-action="add-role">' + esc(t('Rolle hinzufügen')) + '</button>' +
            '</div>' +
            '<p class="orgs-feedback" data-hierarchy-feedback role="status" aria-live="polite"></p>' +
            this.exporter.markup() +
            '<div class="orgs-diagram-workspace" data-diagram-workspace><div class="orgs-organigram-shell" data-hierarchy-board></div></div>';
        var areaSettings =
            '<p class="hint">' + esc(t('Öffne nur den Bereich, den du bearbeiten möchtest.')) + '</p>' +
            '<div class="orgs-compact-list" data-sort-list="areas">' + areas.map(function(pair) { return self.areaCard(pair[0], pair[1]); }).join('') + '</div>';
        var teamViews =
            '<p class="hint">' + esc(t('Die Karten legen fest, welche Rollen und Bereiche gemeinsam in den Teamansichten erscheinen.')) + '</p>' +
            '<div class="orgs-compact-list" data-sort-list="teams" data-organization-teams>' + (data.organizationTeams || []).map(function(team) { return self.teamCard(team); }).join('') + '</div>' +
            '<button type="button" data-action="add-team">' + esc(t('Teamansicht hinzufügen')) + '</button>';
        this.root.innerHTML =
            '<p class="orgs-feedback" data-organization-structure-feedback role="status" aria-live="polite"></p>' +
            '<div class="orgs-structure-grid">' +
                '<section class="orgs-structure-widget" data-widget="hierarchy" aria-labelledby="orgs-hierarchy-heading"><h4 id="orgs-hierarchy-heading">' + esc(t('Direkte Hierarchie und Organigramm')) + '</h4>' + hierarchyHtml + '</section>' +
                '<section class="orgs-structure-widget" data-widget="areas" aria-labelledby="orgs-areas-heading"><h4 id="orgs-areas-heading">' + esc(t('Bürobereiche')) + '</h4>' + areaSettings + '</section>' +
                '<section class="orgs-structure-widget" data-widget="teams" aria-labelledby="orgs-teams-heading"><h4 id="orgs-teams-heading">' + esc(t('Teamansichten')) + '</h4>' + teamViews + '</section>' +
            '</div>';
        this.board.set(data.roles, data.hierarchy || {}, data.areas, data.diagramOrder || [], data.diagramPositions || [], this.leadership);
        this.updateSortControls('areas');
    };

    StructureEditor.prototype.areaCard = function(key, area) {
        var panelId = 'orgs-area-' + key;
        return '<article class="orgs-setting-card" data-setting-card data-area-key="' + esc(key) + '" data-sort-key="' + esc(key) + '" data-sort-kind="areas">' +
            '<header><button type="button" class="orgs-setting-toggle" data-action="toggle-card" aria-expanded="false" aria-controls="' + esc(panelId) + '"><span aria-hidden="true">▸</span><span class="orgs-setting-title"><strong data-card-label>' + esc(area.label) + '</strong><code>' + esc(key) + '</code></span></button>' + this.sortControls(area.label, area.sortOrder) + '</header>' +
            '<div id="' + esc(panelId) + '" class="orgs-setting-panel" data-setting-panel hidden>' +
                '<label>' + esc(t('Anzeigename')) + ' <input data-field="label" value="' + esc(area.label) + '" required></label>' +
                '<details><summary>' + esc(t('Technische Zuordnung')) + '</summary><label>' + esc(t('Nextcloud-Gruppen-ID')) + ' <input data-field="groupId" value="' + esc(area.groupId) + '" required></label></details>' +
            '</div></article>';
    };

    StructureEditor.prototype.teamCard = function(team, expanded) {
        var panelId = 'orgs-team-' + (team.id || 'new');
        return '<article class="orgs-setting-card" data-setting-card data-organization-team>' +
            '<header><button type="button" class="orgs-setting-toggle" data-action="toggle-card" aria-expanded="' + (expanded ? 'true' : 'false') + '" aria-controls="' + esc(panelId) + '"><span aria-hidden="true">▸</span><span class="orgs-setting-title"><strong data-card-label>' + esc(team.label) + '</strong><code data-card-key>' + esc(team.id) + '</code></span></button>' +
            '<button type="button" data-action="remove-team" aria-label="' + esc(t('Teamansicht') + ' ' + team.label + ' ' + t('entfernen')) + '">' + esc(t('Entfernen')) + '</button></header>' +
            '<div id="' + esc(panelId) + '" class="orgs-setting-panel" data-setting-panel' + (expanded ? '' : ' hidden') + '>' +
                '<label>' + esc(t('ID')) + ' <input data-field="id" value="' + esc(team.id) + '" required pattern="[a-z][a-z0-9_-]*"></label>' +
                '<label>' + esc(t('Anzeigename')) + ' <input data-field="label" value="' + esc(team.label) + '" required></label>' +
                '<label>' + esc(t('Rollenschlüssel')) + ' <span class="orgs-field-help">' + esc(t('Kommagetrennte Rollen, die in dieser Ansicht erscheinen.')) + '</span><input data-field="roles" value="' + esc((team.roles || []).join(', ')) + '" required></label>' +
                '<label>' + esc(t('Bereichsschlüssel')) + ' <span class="orgs-field-help">' + esc(t('Optional kommagetrennte Bürobereiche.')) + '</span><input data-field="areas" value="' + esc((team.areas || []).join(', ')) + '"></label>' +
                '<label>' + esc(t('Reihenfolge')) + ' <input data-field="sortOrder" type="number" value="' + esc(team.sortOrder) + '"></label>' +
            '</div></article>';
    };

    StructureEditor.prototype.sortControls = function(label, sortOrder) {
        return '<span class="orgs-sort-controls"><input data-field="sortOrder" type="hidden" value="' + esc(sortOrder) + '">' +
            '<button type="button" class="orgs-sort-handle" draggable="true" data-sort-handle aria-label="' + esc(label + ' ' + t('per Drag-and-drop sortieren')) + '"><span aria-hidden="true">⠿</span></button>' +
            '<button type="button" data-action="move-up" aria-label="' + esc(label + ' ' + t('nach oben verschieben')) + '">↑</button>' +
            '<button type="button" data-action="move-down" aria-label="' + esc(label + ' ' + t('nach unten verschieben')) + '">↓</button></span>';
    };

    StructureEditor.prototype.refreshBoard = function() {
        var hierarchy = this.board.get();
        var diagramOrder = this.board.getDiagramOrder().filter(this.isValidDiagramNode.bind(this));
        var positions = this.board.getPositions();
        Object.keys(positions).forEach(function(nodeId) {
            if (!this.isValidDiagramNode(nodeId)) delete positions[nodeId];
        }, this);
        this.board.set(this.definition.roles, hierarchy, this.definition.areas, diagramOrder, positions, this.leadership);
    };

    StructureEditor.prototype.isValidDiagramNode = function(nodeId) {
        var parts = String(nodeId).split('::');
        var roleKey = parts[0];
        var areaKey = parts.length > 1 ? parts[1] : null;
        var extra = parts.length > 2 ? parts[2] : null;
        if (extra !== null || !this.definition.roles[roleKey]) return false;
        return areaKey === null ? !this.definition.roles[roleKey].areaScoped : Boolean(this.definition.roles[roleKey].areaScoped && this.definition.areas[areaKey]);
    };

    StructureEditor.prototype.toggleCard = function(button) {
        var card = button.closest('[data-setting-card]');
        var panel = card ? card.querySelector('[data-setting-panel]') : null;
        if (!card || !panel) return;
        var expanded = button.getAttribute('aria-expanded') !== 'true';
        button.setAttribute('aria-expanded', String(expanded));
        panel.hidden = !expanded;
    };

    StructureEditor.prototype.addTeam = function() {
        var rows = Array.prototype.slice.call(this.root.querySelectorAll('[data-organization-team]'));
        var ids = new Set(rows.map(function(row) { return row.querySelector('[data-field="id"]').value; }));
        var number = rows.length + 1;
        while (ids.has('view-' + number)) number += 1;
        var sortOrder = Math.max.apply(null, [0].concat(rows.map(function(row) { return Number(row.querySelector('[data-field="sortOrder"]').value) || 0; }))) + 10;
        var list = this.root.querySelector('[data-organization-teams]');
        list.insertAdjacentHTML('beforeend', this.teamCard({ id: 'view-' + number, label: t('Neue Teamansicht'), roles: [], areas: [], sortOrder: sortOrder }, true));
        var last = this.root.querySelector('[data-organization-team]:last-child [data-field="label"]');
        if (last) last.focus();
        this.scheduleSave();
    };

    StructureEditor.prototype.startSort = function(event) {
        var handle = event.target instanceof Element ? event.target.closest('[data-sort-handle]') : null;
        var row = handle ? handle.closest('[data-sort-key]') : null;
        if (!row || !event.dataTransfer) return;
        this.sortDrag = { kind: row.dataset.sortKind, key: row.dataset.sortKey };
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', 'sort:' + this.sortDrag.kind + ':' + this.sortDrag.key);
        row.classList.add('is-sorting');
    };

    StructureEditor.prototype.overSort = function(event) {
        var row = event.target instanceof Element ? event.target.closest('[data-sort-key]') : null;
        if (!row || !this.sortDrag || row.dataset.sortKind !== this.sortDrag.kind || row.dataset.sortKey === this.sortDrag.key) return;
        event.preventDefault();
        row.classList.add('is-sort-over');
        if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
    };

    StructureEditor.prototype.dropSort = function(event) {
        var target = event.target instanceof Element ? event.target.closest('[data-sort-key]') : null;
        if (!target || !this.sortDrag || target.dataset.sortKind !== this.sortDrag.kind) return;
        var list = target.closest('[data-sort-list]');
        var source = Array.prototype.slice.call(list.querySelectorAll('[data-sort-key]')).filter(function(row) { return row.dataset.sortKey === this.sortDrag.key; }, this)[0];
        if (!source || source === target) return this.clearSort();
        event.preventDefault();
        var bounds = target.getBoundingClientRect();
        var insertBefore = event.clientY < bounds.top + bounds.height / 2;
        list.insertBefore(source, insertBefore ? target : target.nextSibling);
        this.clearSort();
        this.syncSortOrders(this.sortDragKind(target));
        this.scheduleSave();
    };

    StructureEditor.prototype.sortDragKind = function(row) { return row.dataset.sortKind; };

    StructureEditor.prototype.moveSortRow = function(button, offset) {
        var row = button.closest('[data-sort-key]');
        var list = row ? row.closest('[data-sort-list]') : null;
        if (!row || !list) return;
        var rows = Array.prototype.slice.call(list.querySelectorAll('[data-sort-key]'));
        var index = rows.indexOf(row);
        var target = rows[index + offset];
        if (!target) return;
        if (offset < 0) list.insertBefore(row, target);
        else list.insertBefore(target, row);
        this.syncSortOrders(row.dataset.sortKind);
        this.scheduleSave();
        button.focus();
    };

    StructureEditor.prototype.syncSortOrders = function(kind) {
        var self = this;
        var list = this.root.querySelector('[data-sort-list="' + kind + '"]');
        if (!list) return;
        var rows = Array.prototype.slice.call(list.querySelectorAll('[data-sort-key]'));
        if (kind === 'areas') {
            rows.forEach(function(row, index) {
                self.definition.areas[row.dataset.sortKey].sortOrder = (index + 1) * 10;
                var input = row.querySelector('[data-field="sortOrder"]');
                if (input) input.value = self.definition.areas[row.dataset.sortKey].sortOrder;
            });
            this.refreshBoard();
        } else if (kind === 'teams') {
            rows.forEach(function(row, index) {
                var idInput = row.querySelector('[data-field="id"]');
                var sortInput = row.querySelector('[data-field="sortOrder"]');
                if (sortInput) sortInput.value = (index + 1) * 10;
            });
        }
        this.updateSortControls(kind);
    };

    StructureEditor.prototype.updateSortControls = function(kind) {
        var rows = Array.prototype.slice.call(this.root.querySelectorAll('[data-sort-list="' + kind + '"] [data-sort-key]'));
        rows.forEach(function(row, index) {
            var up = row.querySelector('[data-action="move-up"]');
            var down = row.querySelector('[data-action="move-down"]');
            if (up) up.disabled = index === 0;
            if (down) down.disabled = index === rows.length - 1;
        });
    };

    StructureEditor.prototype.clearSort = function() {
        this.sortDrag = null;
        var rows = this.root.querySelectorAll('.is-sorting,.is-sort-over');
        Array.prototype.forEach.call(rows, function(element) { element.classList.remove('is-sorting', 'is-sort-over'); });
    };

    /** Sammelt den aktuellen Struktur-Payload (PHP-kompatibel flach encodiert). */
    StructureEditor.prototype.collectParams = function() {
        var params = new URLSearchParams();
        var hierarchy = this.board.get();
        Object.keys(hierarchy).forEach(function(manager) {
            hierarchy[manager].forEach(function(target) {
                params.append('hierarchy[' + manager + '][]', target);
            });
        });
        this.board.getDiagramOrder().filter(this.isValidDiagramNode.bind(this)).forEach(function(nodeId) {
            params.append('diagramOrder[]', nodeId);
        });
        // Freie 2D-Positionen der Organigramm-Karten (Auto-Layout füllt fehlende Knoten).
        var positions = this.board.getPositions();
        Object.keys(positions).filter(this.isValidDiagramNode.bind(this)).forEach(function(nodeId) {
            params.append('diagramPositions[' + nodeId + '][x]', String(positions[nodeId].x));
            params.append('diagramPositions[' + nodeId + '][y]', String(positions[nodeId].y));
        });
        // Visuelle Lesefolge (links oben zeilenweise nach rechts unten) -> Rollen-sortOrder
        this.board.roleReadingOrder().forEach(function(roleKey) {
            params.append('roleOrder[]', roleKey);
        });
        var self = this;
        Object.keys(this.definition.areas).forEach(function(key) {
            var area = self.definition.areas[key];
            var card = self.root.querySelector('[data-area-key="' + key + '"]');
            if (card) {
                area.label = card.querySelector('[data-field="label"]').value.trim();
                area.groupId = card.querySelector('[data-field="groupId"]').value.trim();
            }
            params.append('areas[' + key + '][label]', area.label);
            params.append('areas[' + key + '][groupId]', area.groupId);
            params.append('areas[' + key + '][shortLabel]', area.shortLabel || '');
            params.append('areas[' + key + '][sortOrder]', String(area.sortOrder || 0));
        });
        Array.prototype.slice.call(this.root.querySelectorAll('[data-organization-team]')).forEach(function(row, index) {
            params.append('teams[' + index + '][id]', row.querySelector('[data-field="id"]').value.trim());
            params.append('teams[' + index + '][label]', row.querySelector('[data-field="label"]').value.trim());
            listParam(row.querySelector('[data-field="roles"]').value).forEach(function(role) {
                params.append('teams[' + index + '][roles][]', role);
            });
            listParam(row.querySelector('[data-field="areas"]').value).forEach(function(area) {
                params.append('teams[' + index + '][areas][]', area);
            });
            params.append('teams[' + index + '][sortOrder]', row.querySelector('[data-field="sortOrder"]').value);
        });
        return params;
    };

    StructureEditor.prototype.scheduleSave = function() {
        var self = this;
        if (this.saveTimer) window.clearTimeout(this.saveTimer);
        this.saveTimer = window.setTimeout(function() { self.saveNow(); }, 600);
    };

    StructureEditor.prototype.saveNow = function() {
        var self = this;
        var token = (window.OC && window.OC.requestToken) || (document.querySelector('input[name="requesttoken"]') ? document.querySelector('input[name="requesttoken"]').value : '');
        if (!this.saveUrl || typeof window.fetch !== 'function') return;
        var params = this.collectParams();
        params.append('requesttoken', token);
        this.announce(t('Änderungen werden gespeichert …'));
        window.fetch(this.saveUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'requesttoken': token },
            body: params.toString(),
        }).then(function(response) {
            return response.json().then(function(body) { return { status: response.status, body: body }; });
        }).then(function(result) {
            if (result.body && result.body.success) {
                self.announce(t('Struktur gespeichert.'));
            } else {
                var errors = result.body && result.body.errors ? result.body.errors.join(' ') : t('Speichern fehlgeschlagen.');
                self.announce(errors);
            }
        }).catch(function() {
            self.announce(t('Speichern fehlgeschlagen.'));
        });
    };

    StructureEditor.prototype.announce = function(message) {
        var target = this.root.querySelector('[data-organization-structure-feedback]');
        if (target) target.textContent = message;
    };

    app.StructureEditor = StructureEditor;

    /* ------------------------------------------------------------------ */
    /* Rollen-Overlay: komplette Rollenkonfiguration pro Organigramm-Karte  */
    /* ------------------------------------------------------------------ */

    /** Kleiner DOM-Helfer (per createElement, damit Verhaltenstests das Overlay treiben können). */
    function el(tag, attrs, text) {
        var node = document.createElement(tag);
        if (attrs) {
            Object.keys(attrs).forEach(function(name) {
                if (name === 'text') node.textContent = attrs[name];
                else if (name === 'value') node.value = attrs[name];
                else if (name === 'checked') { node.checked = Boolean(attrs[name]); if (attrs[name]) node.setAttribute('checked', ''); }
                else if (name === 'disabled') { node.disabled = Boolean(attrs[name]); if (attrs[name]) node.setAttribute('disabled', ''); }
                else node.setAttribute(name, attrs[name]);
            });
        }
        if (text != null) node.textContent = text;
        return node;
    }

    var ROLE_BOOL_FLAGS = ['areaScoped', 'managementAreaScoped', 'peerEnabled', 'staffBlock', 'singleOccupant', 'calendarVisible'];
    var ROLE_FLAG_LABELS = {
        areaScoped: 'Bereichsbezogen (Karte je Bürobereich)',
        managementAreaScoped: 'Leitung bereichsbezogen',
        peerEnabled: 'Peer-Rechte im Kalender',
        staffBlock: 'Leitungsblock',
        singleOccupant: 'Alleinbesetzung',
        calendarVisible: 'Im Kalender sichtbar',
    };

    StructureEditor.prototype.confirmAction = function(message, onYes) {
        if (window.OC && window.OC.dialogs && typeof window.OC.dialogs.confirm === 'function') {
            window.OC.dialogs.confirm(message, t('Sicherheitsabfrage'), function(ok) { if (ok) onYes(); });
        } else if (typeof window.confirm === 'function') {
            if (window.confirm(message)) onYes();
        }
    };

    /** Generischer POST an einen Admin-Endpunkt (CSRF via requesttoken); Arrays als key[]. */
    StructureEditor.prototype.postTo = function(url, params) {
        var self = this;
        if (!url || typeof window.fetch !== 'function') {
            return Promise.resolve({ ok: false, status: 0, body: { success: false, errors: [t('Speichern fehlgeschlagen.')] } });
        }
        var token = (window.OC && window.OC.requestToken) || '';
        var body = new URLSearchParams();
        Object.keys(params || {}).forEach(function(key) {
            var value = params[key];
            if (Object.prototype.toString.call(value) === '[object Array]') {
                value.forEach(function(item) { body.append(key + '[]', item); });
            } else {
                body.append(key, value == null ? '' : String(value));
            }
        });
        body.append('requesttoken', token);
        return window.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'requesttoken': token, 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'Accept': 'application/json' },
            body: body.toString(),
        }).then(function(r) {
            return r.json().then(function(j) { return { ok: r.ok, status: r.status, body: j }; });
        }).catch(function() {
            return { ok: false, status: 0, body: { success: false, errors: [t('Speichern fehlgeschlagen.')] } };
        });
    };

    StructureEditor.prototype.saveRoleField = function(roleKey, field, value) {
        var self = this;
        return this.postTo(this.urls.saveRoleField, { roleKey: roleKey, field: field, value: value }).then(function(res) {
            if (res.ok && res.body && res.body.success) {
                if (field === 'roleKey' && res.body.roleKey && res.body.roleKey !== roleKey) {
                    self.renameRoleKey(roleKey, res.body.roleKey);
                }
                if (ROLE_BOOL_FLAGS.indexOf(field) !== -1 && field === 'areaScoped') {
                    self.refreshBoard();
                }
                self.announce(t('Änderung gespeichert'));
            } else {
                var msg = (res.body && res.body.errors && res.body.errors[0]) || t('Speichern fehlgeschlagen.');
                self.announce(msg);
            }
            return res;
        });
    };

    StructureEditor.prototype.renameRoleKey = function(oldKey, newKey) {
        var roles = this.definition.roles;
        if (!roles[oldKey] || roles[newKey]) return;
        var rebuilt = {};
        Object.keys(roles).forEach(function(key) {
            rebuilt[key === oldKey ? newKey : key] = roles[key];
        });
        this.definition.roles = rebuilt;
        if (this.overlayRoleKey === oldKey) this.overlayRoleKey = newKey;
        var board = this.board;
        var hierarchy = board.get();
        Object.keys(hierarchy).forEach(function(manager) {
            hierarchy[manager] = hierarchy[manager].map(function(target) { return target === oldKey ? newKey : target; });
        });
        if (hierarchy[oldKey]) {
            hierarchy[newKey] = hierarchy[oldKey];
            delete hierarchy[oldKey];
        }
        var positions = board.getPositions();
        Object.keys(positions).forEach(function(nodeId) {
            var rolePart = String(nodeId).split('::')[0];
            if (rolePart !== oldKey) return;
            var newNodeId = String(nodeId).includes('::') ? newKey + '::' + String(nodeId).split('::')[1] : newKey;
            positions[newNodeId] = positions[nodeId];
            delete positions[nodeId];
        });
        if (this.leadership.roles[oldKey]) {
            this.leadership.roles[newKey] = this.leadership.roles[oldKey];
            delete this.leadership.roles[oldKey];
        }
        board.set(this.definition.roles, hierarchy, this.definition.areas, board.getDiagramOrder(), positions, this.leadership);
    };

    StructureEditor.prototype.addRole = function() {
        var self = this;
        // Lokal eindeutigen Schlüssel und Neuanlage-Vorschlag für die Gruppe ("new:<name>",
        // serverseitig aufgelöst wie im früheren Tabellen-Flow) erzeugen.
        var n = 1;
        var key = 'rolle_' + n;
        var groupName = 'Rolle-' + n;
        var takenGroups = {};
        this.groupOptions.forEach(function(option) { takenGroups[String(option.groupId)] = true; });
        Object.values(this.definition.roles).forEach(function(role) { if (role.groupId) takenGroups[String(role.groupId)] = true; });
        while (this.definition.roles[key] || takenGroups[groupName]) {
            n += 1;
            key = 'rolle_' + n;
            groupName = 'Rolle-' + n;
        }
        this.postTo(this.urls.addRole, { roleKey: key, label: groupName, shortLabel: groupName, groupId: 'new:' + groupName }).then(function(res) {
            if (!(res.ok && res.body && res.body.success && res.body.roleKey)) {
                var msg = (res.body && res.body.errors && res.body.errors[0]) || t('Speichern fehlgeschlagen.');
                self.announce(msg);
                return;
            }
            var newKey = res.body.roleKey;
            var maxOrder = 0;
            Object.values(self.definition.roles).forEach(function(role) { maxOrder = Math.max(maxOrder, Number(role.sortOrder) || 0); });
            self.definition.roles[newKey] = { groupId: groupName, label: groupName, shortLabel: groupName, sortOrder: maxOrder + 10, areaScoped: false, managementAreaScoped: false, peerEnabled: false, staffBlock: false, singleOccupant: false, calendarVisible: true };
            self.refreshBoard();
            self.scheduleSave();
            self.openRoleOverlay(newKey);
            self.announce(t('Rolle hinzugefügt'));
        });
    };

    StructureEditor.prototype.deleteRole = function(roleKey) {
        var self = this;
        this.postTo(this.urls.deleteRole, { roleKey: roleKey }).then(function(res) {
            if (!(res.ok && res.body && res.body.success)) {
                var msg = (res.body && res.body.errors && res.body.errors[0]) || t('Speichern fehlgeschlagen.');
                self.announce(msg);
                return;
            }
            delete self.definition.roles[roleKey];
            delete self.usedRoleKeys[roleKey];
            delete self.leadership.roles[roleKey];
            var hierarchy = self.board.get();
            delete hierarchy[roleKey];
            Object.keys(hierarchy).forEach(function(manager) {
                hierarchy[manager] = hierarchy[manager].filter(function(target) { return target !== roleKey; });
                if (!hierarchy[manager].length) delete hierarchy[manager];
            });
            var diagramOrder = self.board.getDiagramOrder().filter(function(nodeId) { return nodeId.split('::')[0] !== roleKey; });
            var positions = self.board.getPositions();
            Object.keys(positions).forEach(function(nodeId) {
                if (String(nodeId).split('::')[0] === roleKey) delete positions[nodeId];
            });
            self.closeRoleOverlay();
            self.board.set(self.definition.roles, hierarchy, self.definition.areas, diagramOrder, positions, self.leadership);
            self.scheduleSave();
            self.announce(t('Rolle gelöscht'));
        });
    };

    StructureEditor.prototype.closeRoleOverlay = function() {
        if (this.overlay && this.overlay.remove) this.overlay.remove();
        this.overlay = null;
        this.overlayRoleKey = '';
        this.overlaySaved = {};
        this.overlayDirty = {};
    };

    StructureEditor.prototype.openRoleOverlay = function(roleKey) {
        var role = this.definition.roles[roleKey];
        if (!role) return;
        var self = this;
        this.closeRoleOverlay();
        var usedBy = this.usedRoleKeys[roleKey] || [];
        var locked = usedBy.length > 0;

        var overlay = el('div', { class: 'orgs-role-overlay', role: 'dialog', 'aria-modal': 'true', 'aria-label': role.label + ' ' + t('bearbeiten'), 'data-role-overlay': roleKey });
        var panel = el('div', { class: 'orgs-role-overlay-panel' });
        overlay.appendChild(panel);

        var header = el('header', { class: 'orgs-role-overlay-header' });
        header.appendChild(el('h4', { text: role.label }));
        header.appendChild(el('button', { type: 'button', class: 'orgs-overlay-close', 'data-ov-action': 'close', 'aria-label': t('Schließen') }, '×'));
        panel.appendChild(header);

        var form = el('div', { class: 'orgs-role-overlay-fields' });
        form.appendChild(el('label', { class: 'orgs-ov-field', text: t('Bezeichnung') }));
        form.lastChild.appendChild(el('input', { type: 'text', 'data-ov-field': 'label', value: role.label || '', maxlength: '120', required: '' }));
        form.appendChild(el('label', { class: 'orgs-ov-field', text: t('Kurzbezeichnung') }));
        form.lastChild.appendChild(el('input', { type: 'text', 'data-ov-field': 'shortLabel', value: role.shortLabel || role.label || '', maxlength: '120' }));

        // Gruppe: Dropdown + Umbenennen (Stift -> Eingabefeld -> Speicher-Icon)
        var groupLabel = el('label', { class: 'orgs-ov-field', text: t('Gruppe') });
        var groupSelect = el('select', { 'data-ov-field': 'groupId', required: '' });
        groupSelect.appendChild(el('option', { value: '', text: t('Bitte Gruppe wählen …') }));
        this.groupOptions.forEach(function(option) {
            var opt = el('option', { value: option.exists ? String(option.groupId) : 'new:' + String(option.groupId), text: String(option.label) + (option.exists ? '' : ' (' + t('Gruppe fehlt in Nextcloud – wird beim Speichern neu angelegt') + ')') });
            opt.setAttribute('data-display-name', String(option.label));
            if (String(role.groupId || '') === String(option.groupId)) opt.setAttribute('selected', '');
            groupSelect.appendChild(opt);
        });
        groupLabel.appendChild(groupSelect);
        var renameBtn = el('button', { type: 'button', class: 'icon-rename orgs-ov-rename', 'data-ov-action': 'rename-toggle', 'aria-label': t('Ausgewählte Gruppe umbenennen'), title: t('Ausgewählte Gruppe umbenennen') });
        groupLabel.appendChild(renameBtn);
        form.appendChild(groupLabel);
        var renameEdit = el('div', { class: 'orgs-ov-rename-edit', hidden: '' });
        var renameInput = el('input', { type: 'text', class: 'orgs-ov-rename-input', 'data-ov-field': 'groupDisplayName', value: this.groupDisplayNames[String(role.groupId || '')] || String(role.groupId || ''), maxlength: '255', 'aria-label': t('Gruppenname (in Nextcloud umbenennen)') });
        renameEdit.appendChild(renameInput);
        renameEdit.appendChild(el('button', { type: 'button', class: 'icon-checkmark orgs-ov-rename-save', 'data-ov-action': 'rename-save', 'aria-label': t('Gruppenname speichern'), title: t('Gruppenname speichern') }));
        form.appendChild(renameEdit);

        // Rollenschlüssel: bei App-Logik-Nutzung serverseitig gesperrt -> disabled + Schloss
        var keyLabel = el('label', { class: 'orgs-ov-field', text: t('Rollenschlüssel') });
        var keyInput = el('input', { type: 'text', 'data-ov-field': 'roleKey', value: roleKey, maxlength: '64', required: '', disabled: locked ? '1' : '' });
        if (locked) keyInput.className = 'role-key-locked';
        keyLabel.appendChild(keyInput);
        if (locked) {
            keyLabel.appendChild(el('span', { class: 'role-key-lock icon-lock', 'aria-hidden': 'true' }));
            keyLabel.appendChild(el('span', { class: 'hint', text: t('Von App-Logik verwendet und daher nicht änderbar:') + ' ' + usedBy.join(', ') }));
        }
        form.appendChild(keyLabel);

        // Boolesche Rollen-Flags
        ROLE_BOOL_FLAGS.forEach(function(flag) {
            var flagLabel = el('label', { class: 'orgs-ov-flag', text: t(ROLE_FLAG_LABELS[flag]) });
            flagLabel.appendChild(el('input', { type: 'checkbox', 'data-ov-field': flag, checked: Boolean(role[flag]) ? '1' : '' }));
            form.appendChild(flagLabel);
        });

        // Leitungsebene: Besetzung der Rolle (bzw. je Bereich) inkl. Mehrfachbesetzungs-Hinweis
        if (role.staffBlock && this.leadership.roles[roleKey]) {
            var lead = this.leadership.roles[roleKey];
            var leadBox = el('div', { class: 'orgs-ov-leadership', 'data-ov-leadership': '' });
            leadBox.appendChild(el('p', { class: 'orgs-ov-leadership-title', text: t('Besetzung (Leitungsebene)') }));
            var allPersons = (lead.occupants || []).slice();
            if (role.areaScoped && lead.areas) {
                Object.keys(lead.areas).forEach(function(areaKey) {
                    var areaLabelText = (this.definition.areas[areaKey] && this.definition.areas[areaKey].label) || areaKey;
                    var names = lead.areas[areaKey].map(function(p) { return p.displayName || p.uid; });
                    leadBox.appendChild(el('p', { class: 'orgs-ov-leadership-line', 'data-ov-leadership-line': '', text: t('Bereich') + ' ' + areaLabelText + ': ' + names.join(', ') }));
                    allPersons = allPersons.concat(lead.areas[areaKey]);
                }, this);
            } else if (lead.occupants && lead.occupants.length) {
                leadBox.appendChild(el('p', { class: 'orgs-ov-leadership-line', 'data-ov-leadership-line': '', text: lead.occupants.map(function(p) { return p.displayName || p.uid; }).join(', ') }));
            } else {
                leadBox.appendChild(el('p', { class: 'orgs-ov-leadership-line', 'data-ov-leadership-line': '', text: t('Aktuell keine Person in der Gruppe') }));
            }
            var multiHere = (this.leadership.multiPersons || []).filter(function(mp) {
                return allPersons.some(function(p) { return p.uid === mp.uid; });
            });
            if (multiHere.length) {
                leadBox.appendChild(el('p', { class: 'orgs-ov-leadership-warning', 'data-ov-leadership-warning': '', text: t('Mehrfachbesetzung:') + ' ' + multiHere.map(function(mp) { return (mp.displayName || mp.uid) + ' (' + mp.assignments.join(', ') + ')'; }).join('; ') }));
            }
            form.appendChild(leadBox);
        }

        var footer = el('div', { class: 'orgs-role-overlay-footer' });
        var deleteBtn = el('button', { type: 'button', class: 'orgs-ov-delete', 'data-ov-action': 'delete-role', 'aria-label': t('Rolle löschen (die Nextcloud-Gruppe bleibt erhalten)'), title: t('Rolle löschen (die Nextcloud-Gruppe bleibt erhalten)') }, t('Löschen'));
        footer.appendChild(deleteBtn);
        form.appendChild(footer);
        panel.appendChild(form);
        panel.appendChild(el('p', { class: 'orgs-feedback', 'data-ov-feedback': '', role: 'status', 'aria-live': 'polite' }));
        this.root.appendChild(overlay);
        this.overlay = overlay;
        this.overlayRoleKey = roleKey;

        this.overlaySaved = {};
        this.overlayDirty = {};
        ['label', 'shortLabel', 'roleKey', 'groupDisplayName'].forEach(function(field) {
            var input = overlay.querySelector('[data-ov-field="' + field + '"]');
            if (input) self.overlaySaved[field] = input.value;
        });
        overlay.addEventListener('click', function(event) { self.onOverlayClick(event); });
        overlay.addEventListener('input', function(event) { self.onOverlayInput(event); });
        overlay.addEventListener('change', function(event) { self.onOverlayChange(event); });
        overlay.addEventListener('focusout', function(event) { self.onOverlayFocusout(event); });
        overlay.addEventListener('keydown', function(event) {
            if (event.key === 'Escape') { event.preventDefault(); self.closeRoleOverlay(); }
        });
    };

    StructureEditor.prototype.onOverlayClick = function(event) {
        var target = event.target instanceof Element ? event.target : null;
        var button = target && target.closest ? target.closest('button[data-ov-action]') : null;
        if (!button) {
            if (target && target === this.overlay) this.closeRoleOverlay();
            return;
        }
        var self = this;
        var action = button.dataset.ovAction;
        if (action === 'close') { this.closeRoleOverlay(); return; }
        if (action === 'rename-toggle') {
            var edit = this.overlay.querySelector('.orgs-ov-rename-edit');
            var groupLabel = this.overlay.querySelector('label.orgs-ov-field');
            if (edit) edit.hidden = !edit.hidden;
            if (edit && !edit.hidden) {
                var input = edit.querySelector('input');
                if (input && input.focus) input.focus();
            }
            return;
        }
        if (action === 'rename-save') {
            var input = this.overlay.querySelector('input[data-ov-field="groupDisplayName"]');
            var select = this.overlay.querySelector('select[data-ov-field="groupId"]');
            var current = '';
            if (select && select.options && select.selectedIndex >= 0) {
                var opt = select.options[select.selectedIndex];
                current = (opt.getAttribute('data-display-name') || opt.textContent || '').trim();
            }
            var newName = input ? input.value : '';
            var doSave = function() {
                self.saveRoleField(self.overlayRoleKey, 'groupDisplayName', newName).then(function(res) {
                    if (res.ok && res.body && res.body.success && opt) {
                        opt.setAttribute('data-display-name', newName);
                        opt.textContent = newName;
                    }
                });
            };
            // Sicherheitsabfrage: extern verwaltete Gruppen (z. B. LDAP) können kollidieren.
            if (newName.trim() !== '' && newName !== current) {
                var msg = t('Die Gruppe {group} wird in Nextcloud umbenannt. Wird die Gruppe extern verwaltet (z. B. per LDAP oder andere Synchronisation), kann das Umbenennen Konflikte mit der externen Verwaltung verursachen. Trotzdem umbenennen?').replace('{group}', current || self.overlayRoleKey);
                this.confirmAction(msg, doSave);
            } else {
                doSave();
            }
            return;
        }
        if (action === 'delete-role') {
            // Ein Klick genügt: Sicherheitsabfrage per Dialog, dann Löschen + Overlay schließen.
            var roleLabel = (this.definition.roles[this.overlayRoleKey] || {}).label || this.overlayRoleKey;
            var msg = t('Rolle {role} wirklich löschen? Die Nextcloud-Gruppe bleibt erhalten.').replace('{role}', roleLabel);
            this.confirmAction(msg, function() { self.deleteRole(self.overlayRoleKey); });
            return;
        }
    };

    StructureEditor.prototype.onOverlayInput = function(event) {
        var input = event.target instanceof Element ? event.target : null;
        if (!input || !input.dataset || !input.dataset.ovField) return;
        if (input.type === 'checkbox') return;
        // Textfelder merken nur die Änderung; gespeichert wird immer beim Verlassen (Fokus-out).
        this.overlayDirty[input.dataset.ovField] = input.value;
    };

    StructureEditor.prototype.onOverlayFocusout = function(event) {
        var input = event.target instanceof Element ? event.target : null;
        if (!input || !input.dataset || !input.dataset.ovField) return;
        if (input.type === 'checkbox') return;
        var field = input.dataset.ovField;
        if (!Object.prototype.hasOwnProperty.call(this.overlayDirty, field)) return;
        var value = this.overlayDirty[field];
        delete this.overlayDirty[field];
        if (value === this.overlaySaved[field]) return;
        this.overlaySaved[field] = value;
        this.saveRoleField(this.overlayRoleKey, field, value);
    };

    StructureEditor.prototype.onOverlayChange = function(event) {
        var input = event.target instanceof Element ? event.target : null;
        if (!input || !input.dataset || !input.dataset.ovField) return;
        var field = input.dataset.ovField;
        var value = input.type === 'checkbox' ? (input.checked ? '1' : '0') : input.value;
        this.saveRoleField(this.overlayRoleKey, field, value);
    };

    /* ------------------------------------------------------------------ */
    /* Boot                                                                 */
    /* ------------------------------------------------------------------ */

    function ready(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    ready(function() {
        var root = document.getElementById('organigram-app');
        if (!root) return;
        var dataNode = document.getElementById('organigram-data');
        if (!dataNode) return;
        var data;
        try {
            data = JSON.parse(dataNode.textContent || '{}');
        } catch (error) {
            return;
        }
        new StructureEditor(root, data);
    });

})(window, document);
