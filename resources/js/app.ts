import { createApp } from 'vue'
import Dashboard from './pages/Dashboard.vue'

const app = document.getElementById('webhook-shield-app')

if (app) {
    createApp(Dashboard).mount(app)
}
