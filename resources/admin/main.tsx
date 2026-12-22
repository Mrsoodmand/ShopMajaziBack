import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { createBrowserRouter, Link, Navigate, RouterProvider } from 'react-router';
import { BootContext, type AdminBoot } from './lib/boot';
import Shell from './components/Shell';
import Dashboard from './pages/dashboard/Dashboard';
import OrdersList from './pages/OrdersList';
import OrderDetail from './pages/OrderDetail';
import OrderNew from './pages/OrderNew';
import UsersList from './pages/UsersList';
import UserDetail from './pages/UserDetail';
import ServicesPage from './pages/services/ServicesPage';
import PlatformEditor from './pages/services/PlatformEditor';
import ServiceEditor from './pages/services/ServiceEditor';
import TelegramStarsPage from './pages/services/TelegramStarsPage';
import SeoPage from './pages/seo/SeoPage';
import MediaPage from './pages/media/MediaPage';
import TransactionsPage from './pages/transactions/TransactionsPage';
import CatalogList from './pages/virtual-numbers/CatalogList';
import CatalogEditor from './pages/virtual-numbers/CatalogEditor';
import VirtualNumberSettings from './pages/virtual-numbers/SettingsPage';
import StockList from './pages/stock/StockList';
import StockAdd from './pages/stock/StockAdd';
import StockItem from './pages/stock/StockItem';
import { APPLE, GOOGLE_VOICE } from './pages/stock/config';
import AccountsList from './pages/accounts/AccountsList';
import AccountEditor from './pages/accounts/AccountEditor';
import AccountCategories from './pages/accounts/AccountCategories';
import VerificationList from './pages/verification/VerificationList';
import VerificationEditor from './pages/verification/VerificationEditor';
import PricingPage from './pages/pricing/PricingPage';
import CachePage from './pages/cache/CachePage';
import CaptchaPage from './pages/captcha/CaptchaPage';
import ChatbotPage from './pages/chatbot/ChatbotPage';
import GoftinoPage from './pages/goftino/GoftinoPage';
import SmsPage from './pages/sms/SmsPage';
import GatewaysPage from './pages/gateways/GatewaysPage';
import ExternalCardsPage from './pages/cards/ExternalCardsPage';
import GatewaySitesPage from './pages/gateway-sites/GatewaySitesPage';
import ReferralPage from './pages/referral/ReferralPage';
import IpLocations from './pages/ip/IpLocations';
import IpLocationPage from './pages/ip/IpLocationPage';
import TicketsPage from './pages/tickets/TicketsPage';
import TicketDetail from './pages/tickets/TicketDetail';
import CommentsPage from './pages/comments/CommentsPage';
import ContactMessagesPage from './pages/contact/ContactMessagesPage';
import PostsList from './pages/posts/PostsList';
import PostEditor from './pages/posts/PostEditor';
import PagesList from './pages/pages/PagesList';
import PageEditor from './pages/pages/PageEditor';
import RolesList from './pages/team/RolesList';
import RoleEditor from './pages/team/RoleEditor';
import AdminsList from './pages/team/AdminsList';
import AdminEditor from './pages/team/AdminEditor';
import PartnersList from './pages/partners/PartnersList';
import PartnerEditor from './pages/partners/PartnerEditor';
import OrganizationsPage from './pages/organizations/OrganizationsPage';
import OrganizationRequest from './pages/organizations/RequestDetail';
import AccountRequestsPage from './pages/account-requests/AccountRequestsPage';
import AccountRequestDetail from './pages/account-requests/RequestDetail';
import './styles.css';

function NotFound() {
    return (
        <div className="mx-auto max-w-lg py-20 text-center">
            <h1 className="text-[22px] font-bold">این صفحه در پنل جدید نیست</h1>
            <p className="mt-2 text-muted">بخش‌های دیگر از منوی کناری در پنل قدیمی باز می‌شوند.</p>
            <Link to="/orders" className="btn btn-secondary mt-6">
                رفتن به سفارش‌ها
            </Link>
        </div>
    );
}

const root = document.getElementById('admin-root');

if (root) {
    // Laravel renders the signed-in admin, menu and labels as JSON on the mount element.
    const boot = JSON.parse(root.dataset.boot ?? '{}') as AdminBoot;
    const router = createBrowserRouter(
        [
            {
                element: <Shell />,
                children: [
                    { index: true, element: <Dashboard /> },
                    { path: 'orders', element: <OrdersList /> },
                    { path: 'orders/new', element: <OrderNew /> },
                    { path: 'orders/:id', element: <OrderDetail /> },
                    { path: 'users', element: <UsersList /> },
                    { path: 'users/:id', element: <UserDetail /> },
                    { path: 'organizations', element: <OrganizationsPage /> },
                    { path: 'organizations/requests/:id', element: <OrganizationRequest /> },
                    { path: 'account-requests', element: <AccountRequestsPage /> },
                    { path: 'account-requests/:id', element: <AccountRequestDetail /> },
                    { path: 'services', element: <ServicesPage /> },
                    { path: 'services/platforms/:id', element: <PlatformEditor /> },
                    { path: 'services/:id', element: <ServiceEditor /> },
                    { path: 'telegram-stars', element: <TelegramStarsPage /> },
                    { path: 'seo', element: <SeoPage /> },
                    { path: 'media', element: <MediaPage /> },
                    // One route for the list and an opened transaction, so the list stays mounted while the panel changes.
                    { path: 'transactions/:id?', element: <TransactionsPage /> },
                    // Virtual numbers: services (apps) and countries share one list and one editor.
                    { path: 'virtual-numbers', element: <Navigate to="/virtual-numbers/services" replace /> },
                    { path: 'virtual-numbers/services', element: <CatalogList key="services" kind="services" /> },
                    { path: 'virtual-numbers/services/:id', element: <CatalogEditor key="services" kind="services" /> },
                    { path: 'virtual-numbers/countries', element: <CatalogList key="countries" kind="countries" /> },
                    { path: 'virtual-numbers/countries/:id', element: <CatalogEditor key="countries" kind="countries" /> },
                    { path: 'virtual-numbers/settings', element: <VirtualNumberSettings /> },
                    // Apple ID and Google Voice: one inventory module, two kinds ("new" is the add screen).
                    { path: 'apple-ids', element: <StockList key="apple" kind={APPLE} /> },
                    { path: 'apple-ids/new', element: <StockAdd key="apple" kind={APPLE} /> },
                    { path: 'apple-ids/:id', element: <StockItem key="apple" kind={APPLE} /> },
                    { path: 'google-voice', element: <StockList key="gv" kind={GOOGLE_VOICE} /> },
                    { path: 'google-voice/new', element: <StockAdd key="gv" kind={GOOGLE_VOICE} /> },
                    { path: 'google-voice/:id', element: <StockItem key="gv" kind={GOOGLE_VOICE} /> },
                    { path: 'accounts', element: <AccountsList /> },
                    { path: 'accounts/:id', element: <AccountEditor /> },
                    { path: 'account-categories', element: <AccountCategories /> },
                    { path: 'verification', element: <VerificationList /> },
                    { path: 'verification/:id', element: <VerificationEditor /> },
                    { path: 'pricing', element: <PricingPage /> },
                    { path: 'cache', element: <CachePage /> },
                    { path: 'captcha', element: <CaptchaPage /> },
                    { path: 'chatbot', element: <ChatbotPage /> },
                    { path: 'goftino', element: <GoftinoPage /> },
                    { path: 'sms', element: <SmsPage /> },
                    { path: 'payment-gateways', element: <GatewaysPage /> },
                    { path: 'external-cards', element: <ExternalCardsPage /> },
                    { path: 'gateway-sites', element: <GatewaySitesPage /> },
                    { path: 'referral', element: <ReferralPage /> },
                    { path: 'ip', element: <IpLocations /> },
                    { path: 'ip/:id', element: <IpLocationPage /> },
                    { path: 'tickets', element: <TicketsPage /> },
                    { path: 'tickets/:id', element: <TicketDetail /> },
                    { path: 'comments', element: <CommentsPage /> },
                    { path: 'contact-messages', element: <ContactMessagesPage /> },
                    { path: 'blog', element: <PostsList key="blog" kind="blog" /> },
                    { path: 'blog/:id', element: <PostEditor key="blog" kind="blog" /> },
                    { path: 'news', element: <PostsList key="news" kind="news" /> },
                    { path: 'news/:id', element: <PostEditor key="news" kind="news" /> },
                    { path: 'pages', element: <PagesList /> },
                    { path: 'pages/:id', element: <PageEditor /> },
                    { path: 'roles', element: <RolesList /> },
                    { path: 'roles/:id', element: <RoleEditor key="role" /> },
                    { path: 'admins', element: <AdminsList /> },
                    { path: 'admins/:id', element: <AdminEditor /> },
                    { path: 'partners', element: <PartnersList /> },
                    { path: 'partners/:id', element: <PartnerEditor /> },
                    { path: '*', element: <NotFound /> },
                ],
            },
        ],
        { basename: boot.basePath },
    );

    createRoot(root).render(
        <StrictMode>
            <BootContext.Provider value={boot}>
                <RouterProvider router={router} />
            </BootContext.Provider>
        </StrictMode>,
    );
}
