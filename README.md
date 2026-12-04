# Free Sync Wizard

A lead-generation tool: visitors answer a few questions, connect their ERP (Odoo) and their store (Shopify or WooCommerce), preview what would move, and run a free transfer of products, stock, orders and shipments. Every visitor becomes a scored lead in an admin panel.

- **Putting it live:** see [DEPLOY.md](DEPLOY.md).
- **Run it on your own computer:** `composer install`, `npm install`, copy `.env.example` to `.env`, `php artisan key:generate`, set the database, `php artisan migrate --seed`, then `php artisan serve`, `php artisan queue:work` and `npm run build`.
- **Tests:** `php artisan test`.
- **Admin panel:** `/admin`.

Built with Laravel 12 and Filament 4. Connectors live in `app/Connectors` (one folder per platform, all behind the `Connector` contract), and `config/connectors.php` is where a platform is registered.
