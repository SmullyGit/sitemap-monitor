const { createApp } = Vue;

createApp({
    data() {
        return {
            loading: false,
            timezone: '',
            queue: { pending: 0, processing: 0, failed: 0 },
            projects: [],
            flash: '',
            flashType: 'ok',
            days: ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'],
            projectModal: {
                open: false,
                id: null,
                name: '',
                schedule_day: 1,
                schedule_time: '02:00',
            },
            sitemapModal: {
                open: false,
                id: null,
                projectId: null,
                projectName: '',
                url: '',
            },
            diffModal: {
                open: false,
                loading: false,
                url: '',
                errorMessage: '',
                tab: 'discovered',
                changes: { discovered: [], updated: [], removed: [] },
            },
            historyModal: {
                open: false,
                loading: false,
                searched: false,
                url: '',
                entries: [],
            },
            helpModal: {
                open: false,
            },
        };
    },

    mounted() {
        this.loadDashboard();
    },

    methods: {
        async apiCall(action, payload = null) {
            const opts = payload
                ? {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload),
                }
                : { method: 'GET' };

            const res = await fetch(`index.php?ui_action=${encodeURIComponent(action)}`, opts);
            if (res.status === 401) {
                window.location.reload();
                return null;
            }
            const data = await res.json();
            if (!res.ok || !data.ok) {
                throw new Error(data.error || `Request failed (${res.status})`);
            }
            return data;
        },

        notify(msg, type = 'ok') {
            this.flash = msg;
            this.flashType = type;
            setTimeout(() => {
                if (this.flash === msg) this.flash = '';
            }, 4000);
        },

        dayName(day) {
            return this.days[day] ?? 'Monday';
        },

        formatDate(iso) {
            if (!iso) return '';
            const d = new Date(iso);
            if (Number.isNaN(d.getTime())) return iso;
            return d.toLocaleString(undefined, {
                year: 'numeric',
                month: 'short',
                day: '2-digit',
                hour: '2-digit',
                minute: '2-digit',
            });
        },

        async loadDashboard() {
            this.loading = true;
            try {
                const data = await this.apiCall('dashboard');
                if (!data) return;
                this.projects = data.projects;
                this.queue = data.queue;
                this.timezone = data.timezone;
            } catch (e) {
                this.notify(e.message, 'error');
            } finally {
                this.loading = false;
            }
        },

        openProjectModal(project = null) {
            if (project) {
                this.projectModal = {
                    open: true,
                    id: project.id,
                    name: project.name,
                    schedule_day: project.schedule_day,
                    schedule_time: project.schedule_time,
                };
            } else {
                this.projectModal = {
                    open: true,
                    id: null,
                    name: '',
                    schedule_day: 1,
                    schedule_time: '02:00',
                };
            }
        },

        async saveProject() {
            try {
                const action = this.projectModal.id ? 'update_project' : 'create_project';
                await this.apiCall(action, {
                    id: this.projectModal.id,
                    name: this.projectModal.name,
                    schedule_day: this.projectModal.schedule_day,
                    schedule_time: this.projectModal.schedule_time,
                });
                this.projectModal.open = false;
                this.notify(this.projectModal.id ? 'Project updated.' : 'Project created.');
                await this.loadDashboard();
            } catch (e) {
                this.notify(e.message, 'error');
            }
        },

        async deleteProject(project) {
            if (!confirm(`Delete project "${project.name}" and ALL its sitemaps and history?`)) return;
            try {
                await this.apiCall('delete_project', { id: project.id });
                this.notify('Project deleted.');
                await this.loadDashboard();
            } catch (e) {
                this.notify(e.message, 'error');
            }
        },

        async queueProject(project) {
            try {
                const data = await this.apiCall('queue_project', { id: project.id });
                this.notify(`Queued ${data.queued} sitemap(s) for "${project.name}".`);
                await this.loadDashboard();
            } catch (e) {
                this.notify(e.message, 'error');
            }
        },

        openSitemapModal(project, sitemap = null) {
            this.sitemapModal = {
                open: true,
                id: sitemap ? sitemap.id : null,
                projectId: project.id,
                projectName: project.name,
                url: sitemap ? sitemap.url : '',
            };
        },

        async saveSitemap() {
            try {
                const action = this.sitemapModal.id ? 'update_sitemap' : 'create_sitemap';
                await this.apiCall(action, {
                    id: this.sitemapModal.id,
                    project_id: this.sitemapModal.projectId,
                    url: this.sitemapModal.url,
                });
                this.sitemapModal.open = false;
                this.notify(this.sitemapModal.id ? 'Sitemap updated.' : 'Sitemap added.');
                await this.loadDashboard();
            } catch (e) {
                this.notify(e.message, 'error');
            }
        },

        async deleteSitemap(sitemap) {
            if (!confirm(`Delete sitemap "${sitemap.url}" and its diff history?`)) return;
            try {
                await this.apiCall('delete_sitemap', { id: sitemap.id });
                this.notify('Sitemap deleted.');
                await this.loadDashboard();
            } catch (e) {
                this.notify(e.message, 'error');
            }
        },

        async queueSitemap(sitemap) {
            try {
                const data = await this.apiCall('queue_sitemap', { id: sitemap.id });
                this.notify(data.queued ? 'Sitemap added to crawl queue.' : 'Sitemap is already queued.');
                await this.loadDashboard();
            } catch (e) {
                this.notify(e.message, 'error');
            }
        },

        async openDiffModal(sitemap) {
            this.diffModal = {
                open: true,
                loading: true,
                url: sitemap.url,
                errorMessage: sitemap.crawl_failed ? (sitemap.error_message || 'Crawl failed') : '',
                tab: 'discovered',
                changes: { discovered: [], updated: [], removed: [] },
            };
            try {
                const data = await this.apiCall('sitemap_diff_urls', { sitemap_id: sitemap.id });
                this.diffModal.changes = data.changes;
            } catch (e) {
                this.notify(e.message, 'error');
            } finally {
                this.diffModal.loading = false;
            }
        },

        openHelpModal() {
            this.helpModal.open = true;
        },

        openHistoryModal() {
            this.historyModal = {
                open: true,
                loading: false,
                searched: false,
                url: '',
                entries: [],
            };
        },

        async searchHistory() {
            this.historyModal.loading = true;
            this.historyModal.searched = false;
            try {
                const data = await this.apiCall('page_history', { url: this.historyModal.url, limit: 10 });
                this.historyModal.entries = data.entries;
                this.historyModal.searched = true;
            } catch (e) {
                this.notify(e.message, 'error');
            } finally {
                this.historyModal.loading = false;
            }
        },
    },
}).mount('#app');
