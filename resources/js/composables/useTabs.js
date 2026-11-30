import { ref } from 'vue';
import { router } from '@inertiajs/vue3';

const MAX_TABS = 8;

const URL_TITLES = {
  '/dashboard':                      'Dashboard',
  '/notifications':                  'Thông báo',
  '/crm/customers':                  'Khách hàng',
  '/crm/leads':                      'KH tiềm năng',
  '/sales/quotations':               'Báo giá',
  '/sales/orders':                   'Đơn hàng',
  '/sales/contracts':                'HĐ bán',
  '/sales/commissions':              'Hoa hồng',
  '/sales/sales-returns':            'Trả hàng bán',
  '/warehouse/warehouses':           'Kho hàng',
  '/warehouse/stock-entries':        'Nhập kho',
  '/warehouse/stock-exits':          'Xuất kho',
  '/warehouse/stock-transfers':      'Chuyển kho',
  '/warehouse/project-inventory':    'Tồn kho dự án',
  '/warehouse/suppliers':            'Nhà CC',
  '/catalog/product-categories':     'Danh mục SP',
  '/catalog/products':               'Sản phẩm',
  '/catalog/price-lists':            'Bảng giá',
  '/catalog/services':               'Dịch vụ',
  '/projects/projects':              'Dự án',
  '/support/tickets':                'Tickets',
  '/support/warranties':             'Bảo hành',
  '/purchasing/purchase-orders':     'Đơn mua',
  '/purchasing/purchase-contracts':  'HĐ mua',
  '/purchasing/purchase-invoices':   'HĐ đầu vào',
  '/purchasing/purchase-returns':    'Trả hàng mua',
  '/purchasing/quote-comparisons':   'So sánh báo giá',
  '/accounting/invoices':            'Hóa đơn',
  '/accounting/journal-entries':    'Phiếu KT',
  '/accounting/prepaid-expenses':   'CP trả trước',
  '/accounting/bank-accounts':      'TK ngân hàng',
  '/accounting/payment-terms':      'Điều khoản TT',
  '/accounting/account-codes':      'Hệ thống TK',
  '/accounting/accounting-periods': 'Kỳ kế toán',
  '/documents/documents':            'Chứng từ',
  '/reports/profit/orders':          'LN đơn hàng',
  '/reports/profit/projects':        'LN dự án',
  '/reports/ar/aging':               'Công nợ phải thu',
  '/reports/ar/detail':              'SoCT công nợ thu',
  '/reports/ap/aging':               'Công nợ phải trả',
  '/reports/ap/detail':              'SoCT công nợ trả',
  '/reports/vat':                    'Báo cáo VAT',
  '/reports/inventory':              'Tồn kho',
  '/reports/inventory-integrity':    'Kiểm soát sai lệch kho',
  '/help':                           'Hướng dẫn sử dụng',
  '/reports/cash_flow':              'Thu chi',
  '/reports/income_statement':       'Kết quả KD',
  '/reports/balance_sheet':          'Cân đối KT',
  '/reports/trial_balance':          'Cân đối PS',
  '/reports/general_journal':        'Nhật ký chung',
  '/reports/account_ledger':         'Sổ chi tiết TK',
  '/reports/expense_detail':         'Chi tiết CP',
  '/reports/fixed_assets':           'Tài sản CĐ',
  '/admin/employees-headcount':       'Biến động NS',
  '/reports/company-cashflow':        'Dòng tiền TK công ty',
  '/admin/users':                    'Người dùng',
  '/admin/roles':                    'Phân quyền',
  '/admin/settings':                 'Cài đặt',
  '/admin/fixed-assets':             'TSCĐ',
  '/admin/activity-logs':            'Nhật ký HĐ',
};

function titleFromUrl(url) {
  const path = url.split('?')[0];
  const match = Object.entries(URL_TITLES)
    .filter(([key]) => path === key || path.startsWith(key + '/'))
    .sort((a, b) => b[0].length - a[0].length)[0];
  return match ? match[1] : (path.split('/').filter(Boolean).at(-1)?.replace(/-/g, ' ') || 'Trang');
}

function load() {
  try { return JSON.parse(localStorage.getItem('erp_tabs') || '[]'); } catch { return []; }
}

function save(t) { localStorage.setItem('erp_tabs', JSON.stringify(t)); }

// Singleton — shared across all component instances
const tabs = ref(load());

function normalizeUrl(url) {
  return url.split('?')[0].replace(/\/+$/, '');
}

export function useTabs() {
  function openTab(url) {
    const key = normalizeUrl(url);
    if (tabs.value.find(t => t.url === key)) return;
    if (tabs.value.length >= MAX_TABS) tabs.value.shift();
    tabs.value.push({ url: key, title: titleFromUrl(key) });
    save(tabs.value);
  }

  function closeTab(url, currentUrl) {
    const idx = tabs.value.findIndex(t => t.url === url);
    if (idx === -1) return;
    tabs.value.splice(idx, 1);
    save(tabs.value);
    if (url === normalizeUrl(currentUrl) && tabs.value.length > 0) {
      router.visit(tabs.value[Math.min(idx, tabs.value.length - 1)].url);
    }
  }

  function closeAllTabs(currentUrl) {
    const wasOnTab = tabs.value.some(t => normalizeUrl(currentUrl) === t.url || normalizeUrl(currentUrl).startsWith(t.url + '/'));
    tabs.value = [];
    save(tabs.value);
    if (wasOnTab) router.visit('/dashboard');
  }

  function closeOtherTabs(keepUrl, currentUrl) {
    const keep = tabs.value.find(t => t.url === keepUrl);
    if (!keep) return;
    tabs.value = [keep];
    save(tabs.value);
    const cur = normalizeUrl(currentUrl);
    if (cur !== keepUrl && !cur.startsWith(keepUrl + '/')) {
      router.visit(keepUrl);
    }
  }

  return { tabs, openTab, closeTab, closeAllTabs, closeOtherTabs };
}
