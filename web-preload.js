
(function () {
  var __listenerMap = {};
  var __esHandlerMap = {};
  var __es = null;
  function __revive(value) {
    if (Array.isArray(value)) return value.map(__revive);
    if (value && typeof value === 'object') {
      if (typeof value.__pdfBuffer === 'string') {
        try {
          var bin = atob(value.__pdfBuffer);
          var bytes = new Uint8Array(bin.length);
          for (var i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
          return bytes;
        } catch (_) { return value; }
      }
      if (typeof value.__date === 'string') {
        return new Date(value.__date);
      }
      for (var k in value) value[k] = __revive(value[k]);
    }
    return value;
  }
  function __wire() {
    if (__es) return;
    // /events is behind the same token check as /_rpc, and EventSource cannot
    // send an Authorization header, so the token rides in the query string.
    var t = null;
    try {
      var s = JSON.parse(localStorage.getItem(__SESS_KEY) || 'null');
      t = s && s.tokens && s.tokens.accessToken;
    } catch (_) {}
    __es = new EventSource('/events' + (t ? '?t=' + encodeURIComponent(t) : ''));
    __es.onmessage = function () {};
    // A brand-new EventSource starts with zero listeners. Re-attach every
    // channel the renderer already subscribed to — __wire runs again inside
    // __rewire on sign-in, and without this every session-expired /
    // subscription-blocked / branding-changed event stayed dead for the rest
    // of the session (which is exactly why a rename never repainted the app).
    Object.keys(__esHandlerMap).forEach(function (ch) {
      try { __es.addEventListener(ch, __esHandlerMap[ch]); } catch (_) {}
    });
  }
  // The shell registers its listeners on mount, which on a cold start happens
  // while nobody is signed in yet - so the first /events connection is always
  // unauthenticated and gets refused. Re-open it once a session exists,
  // otherwise session-expired and subscription-blocked would never reach a
  // clinic that signed in after the page loaded.
  function __rewire() {
    if (__es) { try { __es.close(); } catch (_) {} __es = null; }
    __wire();
  }
  function __dispatch(channel, payload) {
    (__listenerMap[channel] || []).slice().forEach(function (fn) { fn(null, payload); });
  }
  var contextBridge = {
    exposeInMainWorld: function (name, obj) { window[name] = obj; if (window.__electronApiReady) window.__electronApiReady(name, obj); }
  };
  var ipcRenderer = {
    invoke: function (channel) {
      var args = Array.prototype.slice.call(arguments, 1)
        .map(function (a) { return a === undefined ? null : a; });
      if (channel === 'open-file-dialog' || channel === 'scan-products-csv' ||
          channel === 'pick-logo-file-select') {
        return __pickAndUpload(channel).then(function (go) {
          if (!go) return channel === 'open-file-dialog'
            ? { success: false, message: 'No file selected' }
            : { success: false, canceled: true };
          return __invokeRpc(channel, args, go.path);
        });
      }
      return __invokeRpc(channel, args, null);
    },
    on: function (channel, listener) {
      __wire();
      if (!__listenerMap[channel]) __listenerMap[channel] = [];
      __listenerMap[channel].push(listener);
      // One wrapper per channel, kept in __esHandlerMap so __wire can put it
      // back on a fresh EventSource after __rewire — a wrapper created here
      // and not stored anywhere would be lost with the connection it was
      // attached to.
      if (!__esHandlerMap[channel]) {
        var handler = function (e) {
          var payload = null;
          try { payload = JSON.parse(e.data); } catch (_) {}
          (__listenerMap[channel] || []).slice().forEach(function (fn) { fn(null, payload); });
        };
        __esHandlerMap[channel] = handler;
        if (__es) __es.addEventListener(channel, handler);
      }
    },
    removeListener: function (channel) {
      __listenerMap[channel] = [];
    }
  };
  var __SESS_KEY = 'podvet_session';
  function __loadSession() {
    try { return JSON.parse(localStorage.getItem(__SESS_KEY) || 'null') || null; } catch (_) { return null; }
  }
  function __saveSession(user, tokens) {
    try { localStorage.setItem(__SESS_KEY, JSON.stringify({ user: user, tokens: tokens })); } catch (_) {}
  }
  function __clearSession() {
    try { localStorage.removeItem(__SESS_KEY); } catch (_) {}
  }
  // After login/switch-clinic/signup, capture the fresh user + tokens so the
  // session survives server restarts (Render wipes ~/.podvet on deploy; the
  // browser keeps the session and re-injects it on every RPC).
  function __captureSession(channel, result) {
    if (channel === 'logout') return __clearSession();
    // A branding save returns the refreshed user so the app shell can repaint
    // in the clinic's new name/logo straight away. The browser copy has to be
    // updated here as well as in the server's store: the /_rpc endpoint
    // re-injects this cached user into the store on every single request, so a
    // server-side-only refresh would be overwritten by the stale pre-save
    // branding on the very next call.
    if (channel === 'branding-update' && result && result.user) {
      var prev = __loadSession();
      if (prev) {
        __saveSession(result.user, prev.tokens);
        // The SSE 'branding-changed' broadcast lands *inside* the handler,
        // i.e. before this reply updated the copy above, so a repaint driven
        // by it alone served the pre-save name/logo. Drop the memoised reads
        // and repaint once the fresh user is actually in place.
        try { if (window.__pvDropSessionCache) window.__pvDropSessionCache(); } catch (_) {}
        try { window.dispatchEvent(new Event('pv:brand-refresh')); } catch (_) {}
      }
    }
    // One login page for everyone: a platform-staff login lands here, so stash
    // the Super Admin token and hand the browser over to /super-admin.
    if (channel === 'login' && result && result.superAdmin && result.token) {
      try { localStorage.setItem('podvet_super_token', result.token); } catch (_) {}
      location.replace('/super-admin');
      return;
    }
    if (channel === 'login' || channel === 'switch-clinic' || channel === 'clinic-signup') {
      if (result && result.user) {
        // The handlers hand the tokens straight back now. They used to be
        // fetched from the server over __get-tokens, but that channel returned
        // the live access + refresh tokens to anyone who asked, so the whole
        // clinic account could be walked off the wire by a stranger. The tokens
        // now travel only in the reply to the sign-in that produced them.
        if (result.tokens && result.tokens.accessToken) {
          __saveSession(result.user, {
            accessToken: result.tokens.accessToken,
            refreshToken: result.tokens.refreshToken,
          });
          __rewire();
        }
        // These three are the moments the clinic identity changes hands:
        // signing in, switching clinic, and creating a clinic with its own
        // logo and name. clinic-branding.js listens for this and re-reads the
        // session, so the sidebar/logo/title/colour repaint in the new
        // clinic's brand immediately. Without it the app kept the platform's
        // PodVet logo and name until a full page reload, which is exactly
        // what a brand-new clinic saw on its very first screen.
        try { window.dispatchEvent(new Event('pv:brand-refresh')); } catch (_) {}
      }
    }
  }
  // Render free tier sleeps after ~15 min idle; the wake-up cold boot can take
  // up to a minute. Retry transient network failures (not RPC errors) so a
  // normal cold start never surfaces as a generic "Failed to load..." toast.
  var __RETRY_DELAYS = [1500, 3000, 6000, 12000, 24000];
  function __fetchWithRetry(url, options, attempt) {
    attempt = attempt || 0;
    return fetch(url, options).then(function (r) {
      return r.json();
    }).catch(function () {
      if (attempt >= __RETRY_DELAYS.length) {
        throw new Error('Could not reach the server. Please try again.');
      }
      return new Promise(function (resolve) {
        setTimeout(function () { resolve(__fetchWithRetry(url, options, attempt + 1)); }, __RETRY_DELAYS[attempt]);
      });
    });
  }
  function __invokeRpc(channel, args, dialogFilePath) {
    var body = { args: args, dialogFilePath: dialogFilePath };
    var sess = __loadSession();
    if (sess && sess.tokens && sess.tokens.accessToken) body.session = sess;
    return __fetchWithRetry('/_rpc/' + encodeURIComponent(channel), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body)
    }).then(function (json) {
      if (json.ok) {
        // The server exchanges an expired access token for a fresh pair and
        // hands the new one back here. Without copying it over, the browser
        // would keep presenting the dead token on every later call and get
        // bounced to the login screen mid-clinic.
        if (json.session && json.session.tokens && json.session.tokens.accessToken) {
          var cur = __loadSession();
          if (cur) __saveSession(cur.user, json.session.tokens);
        }
        __captureSession(channel, json.result);
        return __revive(json.result);
      }
      var err = new Error((json.error && json.error.message) || 'Request failed');
      err.code = (json.error && json.error.code) || undefined;
      throw err;
    });
  }
  function __pickAndUpload(channel) {
    return new Promise(function (resolve) {
      if (!window.__fileInput) {
        window.__fileInput = document.createElement('input');
        window.__fileInput.type = 'file';
        window.__fileInput.style.display = 'none';
        document.body.appendChild(window.__fileInput);
      }
      var input = window.__fileInput;
      // The products importer parses through XLSX.readFile, which already
      // handles .csv and .xlsx identically, but the picker was restricted to
      // '.csv' only. In a browser the accept attribute does not merely
      // validate — it hides every other file type from the OS file dialog, so
      // a user with the obvious .xlsx export of their product list could not
      // select it at all and the dialog just looked broken. Matches the Data
      // Management importer's list, which already allowed all three.
      var accepts = channel === 'scan-products-csv' ? '.csv,.xlsx,.xls'
        : channel === 'pick-logo-file-select' ? '.png,.jpg,.jpeg,.webp'
        : '.json,.xlsx,.xls';
      input.accept = accepts;
      var done = false;
      // Dismissing the OS file dialog fires no 'change' event, so the promise
      // below used to never settle: the importer's spinner stayed on forever
      // and the modal could not be used again. 'cancel' covers the browsers
      // that support it, and the focus fallback covers the rest — regaining
      // window focus with no change event means the user closed the picker.
      var onFocus = function () {
        setTimeout(function () {
          if (done) return;
          done = true;
          resolve(null);
        }, 500);
      };
      input.onchange = function () {
        if (done) return; done = true;
        window.removeEventListener('focus', onFocus);
        var file = input.files && input.files[0];
        if (!file) return resolve(null);
        var upHeaders = { 'X-Filename': encodeURIComponent(file.name) };
        var upSess = __loadSession();
        if (upSess && upSess.tokens && upSess.tokens.accessToken) upHeaders['X-Session-Token'] = upSess.tokens.accessToken;
        fetch('/web-upload', { method: 'POST', headers: upHeaders, body: file })
          .then(function (r) { return r.json(); })
          .then(function (j) { return j.ok ? resolve({ path: j.path, name: j.fileName }) : resolve(null); })
          .catch(function () { resolve(null); });
      };
      input.oncancel = function () {
        if (done) return; done = true;
        window.removeEventListener('focus', onFocus);
        resolve(null);
      };
      window.addEventListener('focus', onFocus, { once: true });
      input.value = '';
      input.click();
    });
  }
  var invoke = function (channel) {
    var args = Array.prototype.slice.call(arguments, 1)
      .map(function (a) { return a === undefined ? null : a; });
    return ipcRenderer.invoke.apply(null, [channel].concat(args));
  };

contextBridge.exposeInMainWorld('electronAPI', {
    // Multi-tenant auth (centralized backend, not the per-clinic MySQL)
    login: (credentials) => invoke('login', credentials),
    clinicSignup: (payload) => invoke('clinic-signup', payload),
    generateReferral: (payload) => invoke('generate-referral', payload),
    switchClinic: (payload) => invoke('switch-clinic', payload),
    getSession: () => invoke("get-session"),
    resumeSession: () => invoke("resume-session"),
    forgotPassword: (payload) => invoke('forgot-password', payload),
    listPlans: () => invoke('list-plans'),
    selectPlan: (planId) => invoke('select-plan', planId),
    getMyClinic: () => invoke('get-my-clinic'),
    listBankAccounts: () => invoke('list-bank-accounts'),
    submitPaymentProof: (payload) => invoke('submit-payment-proof', payload),
    listMyPaymentSubmissions: (params) => invoke('list-my-payment-submissions', params),
    insertUser: (user) => invoke("create-user", user),
    inviteUser: (invite) => invoke("invite-user", invite),
    listInvitations: (page, query) => invoke("list-invitations", page, query),
    resendInvitation: (invitationId) => invoke("resend-invitation", invitationId),
    revokeInvitation: (invitationId) => invoke("revoke-invitation", invitationId),
    uploadFormPageImage: (dataUrl) => invoke("upload-form-page-image", dataUrl),
    createForm: (form) => invoke("create-form", form),
    listForms: (page, query) => invoke("list-forms", page, query),
    getForm: (formId) => invoke("get-form", formId),
    updateForm: (form) => invoke("update-form", form),
    deleteForm: (formId) => invoke("delete-form", formId),
    printFilledForm: (pdfDataUri) => invoke("print-filled-form", { pdfDataUri }),
    addEmployee: (employee) => invoke("add-employee", employee),
    retrieveEmployees: (page, query) => invoke("retrieve-employees", page, query),
    retrieveUsers: (page, query) => invoke("retrieve-users", page, query),
    editEmployee : (employee) => invoke('edit-employee',employee),
    deleteEmployee: (employeeId) => invoke("delete-employee", employeeId),
    deleteUser: (userId) => invoke("delete-user", userId),
    addService : (service) => invoke('add-service',service),
    retrieveServices : () => invoke('retrieve-services'),
    editService : (service) => invoke('edit-service',service),
    deleteService : (serviceId) => invoke('delete-service',serviceId),
    getServices: () => invoke('get-services'),
    // Grooming 
    addGrooming : (service) => invoke('add-grooming',service),
    retrieveGrooming : () => invoke('retrieve-grooming'),
    editGrooming : (service) => invoke('edit-grooming',service),
    // Profile management
    updateProfile: (profileData) => invoke('update-profile', profileData),
    changePassword: (passwordData) => invoke('change-password', passwordData),
    getFirstTimeFee: () => invoke('get-first-time-fee'),
    setFirstTimeFee: (fee) => invoke('set-first-time-fee', fee),
    getDiscountRange: () => invoke('get-discount-range'),
    setDiscountRange: (data) => invoke('set-discount-range', data),
    recordAppointmentPayment: (data) => invoke('record-appointment-payment', data),
    getAppointmentInventoryUsage: (appointmentId) =>
      invoke('get-appointment-inventory-usage', appointmentId),
    deductAppointmentInventory: (data) => invoke('deduct-appointment-inventory', data),
    getPaymentsList: (params) => invoke('get-payments-list', params),
    getAppointmentPaymentDetails: (appointmentId) => invoke('get-appointment-payment-details', appointmentId),
    resetPassword: (payload) => invoke('reset-password', payload),
  
    // Data management
    exportData: (options) => invoke('export-data', options),
    importData: (filePath) => invoke('import-data', filePath),
  
    // Client Management
    retrieveClients: (page, query) => invoke('retrieve-clients', page, query),
    addClient: (clientData) => invoke('add-client', clientData),
    updateClient: (clientId, clientData) => invoke('update-client', clientId, clientData),
    deleteClient: (clientId) => invoke('delete-client', clientId),
    searchClients: (query) => invoke('search-clients', query),
    createClientAndPet: (data) => invoke('create-client-and-pet', data),
    getClientPortalAccount: (clientId) => invoke('get-client-portal-account', clientId),
    createClientPortalAccount: (clientId, email, password) => invoke('create-client-portal-account', clientId, email, password),
    checkDuplicatePhoneNumber: (phoneNumber, excludeClientId) => invoke('check-duplicate-phone-number', phoneNumber, excludeClientId),
     
    // Pet Management
    retrievePetsByClient: (clientId) => invoke('retrieve-pets-by-client', clientId),
    addPet: (petData) => invoke('add-pet', petData),
    updatePet: (petId, petData) => invoke('update-pet', petId, petData),
    deletePet: (petId) => invoke('delete-pet', petId),
    getClientPets: (clientId) => invoke('get-client-pets', clientId),

    // Products Management
    retrieveProducts: (params) => invoke("retrieve-products", params),
    addProduct: (product) => invoke("add-product", product),
    editProduct: (product) => invoke("edit-product", product),
    deleteProduct: (productId) => invoke("delete-product", productId),
    scanProductsCsv: () => invoke("scan-products-csv"),
    confirmProductsImport: (payloads) => invoke("confirm-products-import", payloads),
    retrieveVendors: () => invoke("retrieve-vendors"),
    retrieveVendorsPage: (params) => invoke("retrieve-vendors-page", params),
    getVendorConsignmentPeriodSummary: (params) =>
      invoke("get-vendor-consignment-period-summary", params),
    addVendor: (vendor) => invoke("add-vendor", vendor),
    editVendor: (vendor) => invoke("edit-vendor", vendor),
    deleteVendor: (vendorId) => invoke("delete-vendor", vendorId),
    getVendorSettlementPreview: (params) => invoke("get-vendor-settlement-preview", params),
    createVendorSettlement: (payload) => invoke("create-vendor-settlement", payload),
    retrieveVendorSettlements: (vendorId) => invoke("retrieve-vendor-settlements", vendorId),
    // Stock bought from a vendor: entry + history. Saving/deleting also moves
    // product quantity on the server, so no separate stock call is needed.
    retrieveVendorPurchases: (vendorId) => invoke("retrieve-vendor-purchases", vendorId),
    addVendorPurchase: (payload) => invoke("add-vendor-purchase", payload),
    deleteVendorPurchase: (payload) => invoke("delete-vendor-purchase", payload),
    // Add to your existing contextBridge.exposeInMainWorld
    getClientUnpaidSummary: (params) => invoke('get-client-unpaid-summary', params),
    generateClientUnpaidLedger: (params) => invoke('generate-client-unpaid-ledger', params),
    payAllClientAppointments: (data) => invoke('pay-all-client-appointments', data),
    getClientPaymentHistory: (clientId) => invoke('get-client-payment-history', clientId),

    // Outstanding Product Sales (walk-in Billing credit/partial sales)
    getProductBillingUnpaidClients: (params) => invoke('get-product-billing-unpaid-clients', params),
    getProductBillingUnpaidDetail: (clientId) => invoke('get-product-billing-unpaid-detail', clientId),
    payAllClientBilling: (data) => invoke('pay-all-client-billing', data),

    // Coupons Management
    retrieveCoupons: (params) => invoke("retrieve-coupons", params),
    addCoupon: (coupon) => invoke("add-coupon", coupon),
    editCoupon: (coupon) => invoke("edit-coupon", coupon),
    deleteCoupon: (couponId) => invoke("delete-coupon", couponId),
    searchProducts: (term) => invoke("search-products", term),
    searchProductsByCategory: (term, category) => invoke("search-products-by-category", term, category),
    // Find product by barcode or name
    findProduct: (searchTerm) => invoke("find-product", searchTerm),
    // Apply coupon
    applyCoupon: (couponCode) => invoke("apply-coupon", couponCode),
    // Save completed invoice
    completePayment: (data) => invoke("complete-payment", data),

    // Preview Billing Invoice
    previewBillingInvoice: (data) => invoke("preview-billing-invoice", data),
    generateQuickBill: (data) => invoke('generate-quick-bill', data),
    getQuickBills: (params) => invoke('get-quick-bills', params),
    updateQuickBill: (data) => invoke('update-quick-bill', data),
    deleteQuickBill: (id) => invoke('delete-quick-bill', { id }),

    // Outstanding Quick Bills (custom-invoice credit/partial sales)
    getQuickBillUnpaidClients: (params) => invoke('get-quick-bill-unpaid-clients', params),
    getQuickBillUnpaidDetail: (clientId) => invoke('get-quick-bill-unpaid-detail', clientId),
    payAllClientQuickBills: (data) => invoke('pay-all-client-quick-bills', data),

    generateAppointmentInvoice: (appointmentId) =>
      invoke("generate-appointment-invoice", appointmentId),

    // Appointment Management
    getAppointments: (params) => invoke('get-appointments', params),
    createAppointment: (appointmentData) => invoke('create-appointment', appointmentData),
    updateAppointmentStatus: (appointmentId, status) => invoke('update-appointment-status', appointmentId, status),
    updateAppointment: (data) => invoke('update-appointment', data),
    deleteAppointment: (appointmentId) => invoke('delete-appointment', appointmentId),
    updateAppointmentPaymentStatus: (appointmentId, paymentStatus, couponCode = null) => invoke('update-appointment-payment-status', appointmentId, paymentStatus, couponCode),
    getAppointmentForBilling: (appointmentId) => invoke('get-appointment-for-billing', appointmentId),
    updateAppointmentService: (data) => invoke('update-appointment-service', data),
    removeAppointmentService: (appointmentServiceId) => invoke('remove-appointment-service', appointmentServiceId),
    addServiceToAppointment: (data) => invoke('add-service-to-appointment', data),
    reprintAppointmentInvoice: (id) => invoke("reprint-appointment-invoice", id),
    // Consent Form Generation
    generateConsentForm: (appointmentData) => invoke('generate-consent-form', appointmentData),

    // File management
    openFileDialog: () => invoke('open-file-dialog'),
    debugExcel: (filePath) => invoke('debug-excel', filePath),

    // Reports Management
    getReportsData: (filters) => invoke('get-reports-data', filters),
    getUpcomingBirthdays: () => invoke('get-upcoming-birthdays'),

    // Reminders
    getReminders: (params) => invoke('get-reminders', params),
    getReminderByEntity: (entity_type, entity_id) => invoke('get-reminder-by-entity', { entity_type, entity_id }),
    listRemindersByEntity: (entity_type, entity_id) => invoke('list-reminders-by-entity', { entity_type, entity_id }),
    addReminder: (data) => invoke('add-reminder', data),
    dismissReminder: (id) => invoke('dismiss-reminder', id),
    deleteReminder: (entity_type, entity_id) => invoke('delete-reminder', { entity_type, entity_id }),
    // By-id — for individually editing/removing one pet-direct reminder
    // out of several (deleteReminder above deletes ALL reminders for an
    // entity, which is wrong once an entity can carry more than one).
    updateReminder: (data) => invoke('update-reminder', data),
    deleteReminderById: (id) => invoke('delete-reminder-by-id', id),

    // Expense Categories
    getExpenseCategories: () => invoke('get-expense-categories'),
    addExpenseCategory: (data) => invoke('add-expense-category', data),
    updateExpenseCategory: (data) => invoke('update-expense-category', data),
    deleteExpenseCategory: (id) => invoke('delete-expense-category', id),

    // Expenses
    getExpenses: (filters) => invoke('get-expenses', filters),
    addExpense: (data) => invoke('add-expense', data),
    updateExpense: (data) => invoke('update-expense', data),
    deleteExpense: (id) => invoke('delete-expense', id),
    getExpenseTotal: (filters) => invoke('get-expense-total', filters),
    downloadExpensePDF: (filters) => invoke('download-expense-pdf', filters),
    
    openWhatsApp: (url) => invoke('open-whatsapp', url),

    updateUser: (data) => invoke('update-user', data),

    printPOSSlip: (data) => invoke("print-pos-slip", data),
    
    isLabPrintEnabled: () => invoke("is-lab-print-enabled"),
    printLabSlip: (data) => invoke("print-lab-slip", data),
    printPdfBuffer: (data, fileName) => invoke("print-pdf-buffer", { data, fileName }),
    printPdfFile: (filePath) => invoke("print-pdf-file", filePath),

    deleteTransaction: (data) => invoke('delete-transaction', data),

    getAppointmentInvoicePayload: (appointmentId) =>
  invoke("get-appointment-invoice-payload", appointmentId),

  getProductsTransactions: (filters) => invoke('get-products-transactions', filters),
deleteProductTransaction: (payload) => invoke('delete-product-transaction', payload),
getExpensesList: (filters) => invoke('get-expenses-list', filters),

getTimeFormat: () => invoke("get-time-format"),
setTimeFormat: (data) => invoke("set-time-format", data),

  // EMR handlers
  recordsSearchPets:      (query) => invoke('records-search-pets', query),
  recordsGetRecent:       (opts)  => invoke('records-get-recent', opts),
  recordsGetStats:        ()      => invoke('records-get-stats'),
  recordsGetRecentVisitSummary: (petId) => invoke('records-get-recent-visit-summary', petId),
  recordsGetSoapNotes:    (petId) => invoke('records-get-soap-notes', petId),
  recordsGetSoapNoteByAppointment: (appointmentId) => invoke('records-get-soap-note-by-appointment', appointmentId),
  recordsAddSoapNote:     (data)  => invoke('records-add-soap-note', data),
  recordsUpdateSoapNote:  (data)  => invoke('records-update-soap-note', data),
  recordsDeleteSoapNote:  (id)    => invoke('records-delete-soap-note', id),
  recordsGetVaccinations:   (petId) => invoke('records-get-vaccinations', petId),
  recordsAddVaccination:    (data)  => invoke('records-add-vaccination', data),
  recordsDeleteVaccination: (id)    => invoke('records-delete-vaccination', id),
  recordsGetPrescriptions:   (petId) => invoke('records-get-prescriptions', petId),
  recordsAddPrescription:    (data)  => invoke('records-add-prescription', data),
  recordsDeletePrescription: (id)    => invoke('records-delete-prescription', id),
  recordsGetLabResults:   (petId) => invoke('records-get-lab-results', petId),
  recordsAddLabResult:    (data)  => invoke('records-add-lab-result', data),
  recordsDeleteLabResult: (id)    => invoke('records-delete-lab-result', id),
  recordsGetProcedures:   (petId) => invoke('records-get-procedures', petId),
  recordsAddProcedure:    (data)  => invoke('records-add-procedure', data),
  recordsDeleteProcedure: (id)    => invoke('records-delete-procedure', id),
  recordsUpdateVaccination: (data) => invoke('records-update-vaccination', data),
  recordsUpdatePrescription: (data) => invoke('records-update-prescription', data),
  recordsUpdateLabResult: (data) => invoke('records-update-lab-result', data),
  recordsUpdateProcedure: (data) => invoke('records-update-procedure', data),
  getVeterinarians: () => invoke('get-veterinarians'),
  generatePrescriptionPdf: (data) => invoke('generate-prescription-pdf', data),
  recordsGetSoapTestsAdvised: (soapNoteId) => invoke('records-get-soap-tests-advised', soapNoteId),
recordsSetSoapTestsAdvised: (data)       => invoke('records-set-soap-tests-advised', data),
recordsGetDewormings:    (petId) => invoke('records-get-dewormings', petId),
recordsAddDeworming:     (data)  => invoke('records-add-deworming', data),
recordsUpdateDeworming:  (data)  => invoke('records-update-deworming', data),
recordsDeleteDeworming:  (id)    => invoke('records-delete-deworming', id),
recordsGetBodyWeightRecords:    (petId) => invoke('records-get-body-weight-records', petId),
recordsAddBodyWeightRecord:     (data)  => invoke('records-add-body-weight-record', data),
recordsUpdateBodyWeightRecord:  (data)  => invoke('records-update-body-weight-record', data),
recordsDeleteBodyWeightRecord:  (id)    => invoke('records-delete-body-weight-record', id),
  
  pickLogoFileSelect: () => invoke("pick-logo-file-select"),
getLogoPreview: (filePath) => invoke("get-logo-preview", filePath),

setBrandingSettings: (data) => invoke("set-branding-settings", data),
getBrandingSettings: ()     => invoke("get-branding-settings"),

// Pre-payment discounts
getAppointmentPrediscount:    (data) => invoke('get-appointment-prediscount', data),
saveAppointmentPrediscount:   (data) => invoke('save-appointment-prediscount', data),
removeAppointmentPrediscount: (data) => invoke('remove-appointment-prediscount', data),

  getAppointmentProducts: (appointmentId) =>
  invoke('get-appointment-products', appointmentId),
  getAppointmentProductsDisplay: (appointmentId) =>
  invoke("get-appointment-products-display", appointmentId),
  addAppointmentProduct: (data) => invoke('add-appointment-product', data),
  removeAppointmentProduct: (data) => invoke('remove-appointment-product', data),


  patientsGetList:     (opts)  => invoke('patients-get-list', opts),
  patientsGetSpecies:  ()      => invoke('patients-get-species'),
  patientsGetPet:      (id)    => invoke('patients-get-pet', id),
  patientsGetSoapNotes:(id)    => invoke('patients-get-soap-notes', id),

  scanProductImage: (args) => invoke("scan-product-image", args),
  refineSoapText: (data) => invoke("refine-soap-text", data),
  refineReminderNote: (data) => invoke("refine-reminder-note", data),

  recordsGetReports: (petId) => invoke("records-get-reports", petId),
  recordsAddReport: (payload) => invoke("records-add-report", payload),
  recordsUpdateReport: (payload) => invoke("records-update-report", payload),
  recordsDeleteReport: (id) => invoke("records-delete-report", id),
  openExternalLink: (url) => invoke("open-external-link", url),

  // Auto-update
  onUpdateEvent: (callback) => {
    const listener = (_event, data) => callback(data);
    ipcRenderer.on('update-event', listener);
    return () => ipcRenderer.removeListener('update-event', listener);
  },
  restartAppToUpdate: () => invoke('restart-app-to-update'),

  // Subscription enforcement — fired whenever any SaaS API call comes back
  // 402 (no plan / expired / clinic suspended); see handlers/saasClient.js.
  onSubscriptionBlocked: (callback) => {
    const listener = (_event, data) => callback(data);
    ipcRenderer.on('subscription-blocked', listener);
    return () => ipcRenderer.removeListener('subscription-blocked', listener);
  },

  // Session expiry — fired when tryRefresh() determines the refresh token
  // itself is dead (expired/revoked/blacklisted), not just racing another
  // refresh; see handlers/saasClient.js.
  onSessionExpired: (callback) => {
    const listener = () => callback();
    ipcRenderer.on('session-expired', listener);
    return () => ipcRenderer.removeListener('session-expired', listener);
  },

  // Clinic branding changed — fired by the branding-update handler in
  // handlers/settingsHandlers.js after a successful save. The renderer uses it
  // to re-read the session and repaint the sidebar logo/name, tab title and
  // favicons with the clinic's own branding, so a rename or a new logo shows up
  // immediately instead of only after a page reload.
  onBrandingChanged: (callback) => {
    const listener = (_event, data) => callback(data);
    ipcRenderer.on('branding-changed', listener);
    return () => ipcRenderer.removeListener('branding-changed', listener);
  },

  // Fired when the user clicks a native reminder notification (see
  // handlers/reminderNotifications.js) — payload is the route to switch to.
  onNavigateTo: (callback) => {
    const listener = (_event, targetPath) => callback(targetPath);
    ipcRenderer.on('navigate-to', listener);
    return () => ipcRenderer.removeListener('navigate-to', listener);
  },

  // Notification bell (top nav) — same fired-reminder records that drive
  // the native OS notifications, see handlers/reminderNotifications.js.
  getReminderNotifications: () => invoke('get-reminder-notifications'),
  markReminderNotificationRead: (id) => invoke('mark-reminder-notification-read', id),
  // No payload — just a signal that the background checker fired a new
  // notification, so the bell should refetch getReminderNotifications().
  onReminderNotificationsUpdated: (callback) => {
    const listener = () => callback();
    ipcRenderer.on('reminder-notifications-updated', listener);
    return () => ipcRenderer.removeListener('reminder-notifications-updated', listener);
  },

  // Branches
  branchesGetAll: () => invoke('branches-get-all'),
  branchesAdd: (branch) => invoke('branches-add', branch),
  branchesUpdate: (branch) => invoke('branches-update', branch),
  branchesUpdateContactInfo: (data) => invoke('branches-update-contact-info', data),
  branchesDelete: (branchId) => invoke('branches-delete', branchId),

  // Clinic branding (shared logo/name/color — see get-branding-settings/
  // set-branding-settings for the legacy per-machine electron-store version,
  // still used for bank details/POS toggles which this migration didn't touch)
  brandingGet: () => invoke('branding-get'),
  brandingUpdate: (data) => invoke('branding-update', data),
  brandingUploadLogo: (dataUrl) => invoke('branding-upload-logo', dataUrl),

  logout: () => invoke("logout"),

  // Boarding
  boardingGetCageTypes: () => invoke("boarding-get-cage-types"),
  boardingAddCageType: (data) => invoke("boarding-add-cage-type", data),
  boardingUpdateCageType: (data) => invoke("boarding-update-cage-type", data),
  boardingDeleteCageType: (id) => invoke("boarding-delete-cage-type", { id }),
  boardingGetSettings: () => invoke("boarding-get-settings"),
  boardingUpdateSettings: (data) => invoke("boarding-update-settings", data),
  boardingGetCageUnits: () => invoke("boarding-get-cage-units"),
  boardingGetFreeUnits: () => invoke("boarding-get-free-units"),
  boardingGetCageUnitsWithStatus: () => invoke("boarding-get-cage-units-with-status"),
  boardingCreateStay: (data) => invoke("boarding-create-stay", data),
  boardingGetStay: (id) => invoke("boarding-get-stay", { id }),
  boardingUpdateStay: (data) => invoke("boarding-update-stay", data),
  boardingDeleteStay: (id) => invoke("boarding-delete-stay", { id }),
  boardingPreviewCheckoutBilling: (id) => invoke("boarding-preview-checkout-billing", { id }),
  boardingCheckoutStay: (data) => invoke("boarding-checkout-stay", data),
  boardingGetActiveStays: (params) => invoke("boarding-get-active-stays", params),
  boardingGetStaysForPet: (petId) => invoke("boarding-get-stays-for-pet", { pet_id: petId }),
  boardingLogFeeding: (data) => invoke("boarding-log-feeding", data),
  boardingGetCareLog: (stayId) => invoke("boarding-get-care-log", { stay_id: stayId }),
  boardingGetVitalsHistory: (stayId) => invoke("boarding-get-vitals-history", { stay_id: stayId }),
  boardingHasVitalsCheck: (stayId) => invoke("boarding-has-vitals-check", { stay_id: stayId }),
  boardingAddMedication: (data) => invoke("boarding-add-medication", data),
  boardingGetMedications: (stayId) => invoke("boarding-get-medications", { stay_id: stayId }),
  boardingLogMedicationAdministered: (data) => invoke("boarding-log-medication-administered", data),
  boardingDiscontinueMedication: (medicationId) => invoke("boarding-discontinue-medication", { medication_id: medicationId }),
  recordBoardingPayment: (data) => invoke("record-boarding-payment", data),
  boardingSaveCheckoutInvoice: (stayId) => invoke("boarding-save-checkout-invoice", { stay_id: stayId }),
  boardingPreviewCheckoutInvoice: (data) => invoke("boarding-preview-checkout-invoice", data),
  boardingPrintCheckoutInvoice: (data) => invoke("boarding-print-checkout-invoice", data),
  boardingPreviewConsentForm: (stayId) => invoke("boarding-preview-consent-form", { stay_id: stayId }),
  boardingPrintConsentForm: (stayId) => invoke("boarding-print-consent-form", { stay_id: stayId }),
  boardingPreviewHospitalizationSummary: (stayId) => invoke("boarding-preview-hospitalization-summary", { stay_id: stayId }),
  boardingPrintHospitalizationSummary: (stayId) => invoke("boarding-print-hospitalization-summary", { stay_id: stayId }),
  boardingPreviewDailySummary: (data) => invoke("boarding-preview-daily-summary", data),
  boardingPrintDailySummary: (data) => invoke("boarding-print-daily-summary", data)
});

  window.electronAPI.restartAppToUpdate = function () { return invoke('restart-app-to-update'); };
  window.electronAPI.openExternalLink = function (url) { window.open(url, '_blank'); return Promise.resolve(); };
  window.electronAPI.openWhatsApp = function (url) { window.open(url, '_blank'); return Promise.resolve(); };

  // Clinic-side helpers used by the buttons patched into the built bundle:
  // approve a customer's pending appointment request, and create a customer
  // portal login to share with them. Self-contained so the bundle itself only
  // needs a one-line onClick.
  window.__pvApproveAppointment = function (appointmentId) {
    if (!appointmentId) return;
    if (!window.confirm('Approve this appointment request?')) return;
    window.electronAPI.updateAppointmentStatus(appointmentId, 'Confirmed').then(function (result) {
      if (result && result.success) {
        window.location.reload();
      } else {
        window.alert((result && (result.error || result.message)) || 'Could not approve the appointment.');
      }
    }).catch(function (err) {
      window.alert((err && err.message) || 'Could not approve the appointment.');
    });
  };
  window.__pvClientPortal = function (clientId, clientName) {
    window.electronAPI.getClientPortalAccount(clientId).then(function (result) {
      var info = (result && result.data) || {};
      var label = clientName ? (' for ' + clientName) : '';
      var email = window.prompt('Portal login email' + label + ':', info.email || '');
      if (email === null) return;
      email = String(email).trim();
      if (!email) { window.alert('Email is required.'); return; }
      var password = window.prompt('Password to share with the customer (leave blank to auto-generate):', '');
      if (password === null) return;
      window.electronAPI.createClientPortalAccount(clientId, email, password ? password : undefined).then(function (res) {
        if (res && res.success) {
          var d = res.data || {};
          window.alert('Portal account ready.\n\nLogin email: ' + d.email + '\nPassword: ' + d.password + '\nPortal link: ' + (d.portalPath || '/portal') + '\n\nShare these details with the customer.');
        } else {
          window.alert((res && (res.message || res.error)) || 'Could not create the portal account.');
        }
      }).catch(function (err) {
        window.alert((err && err.message) || 'Could not create the portal account.');
      });
    }).catch(function (err) {
      window.alert((err && err.message) || 'Could not load the portal account.');
    });
  };

  // Data Management > Export. The handler builds the workbook and returns it
  // as base64; the Settings screen only reads result.message and never touches
  // filePath, so on its own the click produced a success toast and no file at
  // all. Turn the base64 into a real browser download here, in the preload,
  // rather than rebuilding the React bundle just for this.
  (function () {
    var original = window.electronAPI.exportData;
    if (!original) return;
    window.electronAPI.exportData = function (options) {
      return original.call(window.electronAPI, options).then(function (result) {
        if (!result || !result.success || !result.base64) return result;
        try {
          var bin = atob(result.base64);
          var bytes = new Uint8Array(bin.length);
          for (var i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
          var blob = new Blob([bytes], {
            type: result.mimeType || 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
          });
          var url = URL.createObjectURL(blob);
          var a = document.createElement('a');
          a.href = url;
          a.download = result.fileName || ('podvet-data-export-' + Date.now() + '.xlsx');
          a.style.display = 'none';
          document.body.appendChild(a);
          a.click();
          document.body.removeChild(a);
          setTimeout(function () { URL.revokeObjectURL(url); }, 30000);
        } catch (err) {
          console.error('Data export download failed:', err);
        }
        // Don't keep a full copy of the workbook alive in the caller's result.
        try { delete result.base64; } catch (_) { result.base64 = undefined; }
        return result;
      });
    };
  })();
  // Session reads for the route guard and the sidebar.
  //
  // Both of these used to be HTTP round trips on every single call, and the
  // route guard mounts one of these around most pages and renders a full-screen
  // spinner until it resolves. That is why clicking through the app kept
  // flashing: the pages with no guard drew straight away, while Boarding and
  // everything below it - which are the guarded ones - tore the shell down and
  // rebuilt it once the round trip came back. The sidebar calls getSession()
  // too, so a single navigation could fire the same request several times over.
  //
  // Who is signed in changes rarely, and every way it can change already
  // passes through this file, so the read is cached in memory and dropped on
  // those events instead. Caching only affects what the UI decides to draw:
  // the server still authorises every real request, so a cached read can never
  // grant access the user would not have had anyway.
  (function () {
    var TTL = 15000;
    var cache = {};
    var inflight = {};

    function memoize(name) {
      var original = window.electronAPI[name];
      if (!original) return;
      window.electronAPI[name] = function () {
        var hit = cache[name];
        // Serve the recent copy immediately, and let the request already in
        // flight refresh it for the next caller.
        if (hit && Date.now() - hit.at < TTL) return Promise.resolve(hit.value);
        if (inflight[name]) return inflight[name];
        inflight[name] = original.apply(window.electronAPI, arguments).then(function (result) {
          cache[name] = { value: result, at: Date.now() };
          delete inflight[name];
          return result;
        }, function (err) {
          // Never keep a failed read: the caller must be able to retry.
          delete cache[name];
          delete inflight[name];
          throw err;
        });
        return inflight[name];
      };
    }
    ['getSession', 'resumeSession'].forEach(memoize);

    // Sign in, sign out and switching clinic all change the answer, so the
    // cache has to go with them - otherwise the guard would happily keep
    // authorising whoever was signed in a moment ago.
    //
    // The epoch is what the route guard watches. The guard holds its pending
    // session check on the module so that suspending it needs no state update
    // during render, which means it cannot notice a stale answer on its own -
    // it has to be told. Bumping the epoch here is that signal, and it also
    // covers a role change that arrives without a fresh login.
    function bumpEpoch() {
      try { window.__pvSessionEpoch = (window.__pvSessionEpoch || 0) + 1; } catch (_) {}
    }
    ['login', 'logout', 'switchClinic', 'clinicSignup', 'brandingUpdate'].forEach(function (name) {
      var original = window.electronAPI[name];
      if (!original) return;
      window.electronAPI[name] = function () {
        cache = {};
        inflight = {};
        bumpEpoch();
        var out = original.apply(window.electronAPI, arguments);
        // A concurrent read (the repaint an SSE event triggers, another tab's
        // guard) can re-fill the cache with the pre-change session while this
        // call is still in flight, and that stale copy would then outlive it.
        return Promise.resolve(out).then(function (r) {
          cache = {};
          inflight = {};
          bumpEpoch();
          return r;
        });
      };
    });

    // Publish the dropper so the RPC path in the bootstrap above can flush the
    // cache the moment it writes the fresh session to localStorage.
    window.__pvDropSessionCache = function () {
      cache = {};
      inflight = {};
      bumpEpoch();
    };
  })();

  // The branding save is broadcast from inside its own handler — before the RPC
  // reply has updated this tab's copy of the session — and in every other open
  // tab no reply arrives at all. Apply the user the handler broadcasts (so this
  // tab's later RPCs carry the new name/logo instead of the stale one), flush
  // the memoised session reads, then repaint.
  ipcRenderer.on('branding-changed', function (_evt, payload) {
    var fresh = payload && payload.user;
    if (fresh) {
      try {
        var prev = __loadSession();
        if (prev) __saveSession(fresh, prev.tokens);
      } catch (_) {}
    }
    if (window.__pvDropSessionCache) window.__pvDropSessionCache();
    try { window.dispatchEvent(new Event('pv:brand-refresh')); } catch (_) {}
  });
  window.electronAPI.printPdfFile = function (pdfPath) {
    if (pdfPath) window.open('/serve-file?path=' + encodeURIComponent(pdfPath) + '&inline=1', '_blank');
    return Promise.resolve({ success: true });
  };
  window.electronAPI.printPdfBuffer = function (payload) {
    try {
      var d = (payload && payload.data) || payload;
      var bytes = typeof d === 'string' ? atob(d) : null;
      if (payload && payload.data && typeof payload.data === 'object' && payload.data.data) {
        bytes = payload.data.data.map(function (b) { return String.fromCharCode(b); }).join('');
      }
      if (bytes) {
        var blob = new Blob([Uint8Array.from(bytes, function (c) { return c.charCodeAt(0); })], { type: 'application/pdf' });
        window.open(URL.createObjectURL(blob), '_blank');
      }
    } catch (_) {}
    return Promise.resolve({ success: true });
  };

  // Printing in a browser: the server returns the slip, summary or report
  // as a PDF and the browser opens it, where the normal print dialog works.
  // Physical receipt printers are not reachable from a web page.
  function __openPdfBytes(data, download) {
    if (!data || typeof data.length !== 'number') return false;
    var blob = new Blob([data], { type: 'application/pdf' });
    var url = URL.createObjectURL(blob);
    if (download) {
      var a = document.createElement('a');
      a.href = url; a.download = download; a.style.display = 'none';
      document.body.appendChild(a); a.click(); document.body.removeChild(a);
    } else {
      window.open(url, '_blank');
    }
    setTimeout(function () { URL.revokeObjectURL(url); }, 60000);
    return true;
  }
  ['printPOSSlip', 'printLabSlip', 'boardingPrintConsentForm', 'boardingPrintDailySummary',
   'boardingPrintHospitalizationSummary', 'boardingPrintCheckoutInvoice', 'downloadExpensePDF'].forEach(function (name) {
    var original = window.electronAPI[name];
    if (!original) return;
    window.electronAPI[name] = function () {
      return Promise.resolve(original.apply(window.electronAPI, arguments)).then(function (result) {
        if (result && result.success && result.data) {
          __openPdfBytes(result.data, name === 'downloadExpensePDF' ? (result.fileName || 'expenses.pdf') : null);
          try { delete result.data; } catch (_) {}
        }
        return result;
      });
    };
  });
  window.electronAPI.printFilledForm = function (pdfDataUri) {
    try {
      var uri = typeof pdfDataUri === 'string' ? pdfDataUri : (pdfDataUri && pdfDataUri.pdfDataUri);
      var bin = atob(String(uri).split(',')[1] || '');
      var bytes = new Uint8Array(bin.length);
      for (var i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
      __openPdfBytes(bytes, null);
      return Promise.resolve({ success: true });
    } catch (err) {
      return Promise.resolve({ success: false, error: 'Could not open the form for printing' });
    }
  };

  function __rewriteFileUris(root) {
    root = root || document;
    var els = root.querySelectorAll ? root.querySelectorAll('iframe[src^="file:"], img[src^="file:"], a[href^="file:"]') : [];
    for (var i = 0; i < els.length; i++) {
      var el = els[i];
      var attr = el.tagName === 'A' ? 'href' : 'src';
      var val = el.getAttribute(attr);
      if (!val || val.indexOf('file:') !== 0) continue;
      var p = val;
      if (p.indexOf('file:///') === 0) p = p.substring(7);
      else if (p.indexOf('file://') === 0) p = p.substring(7);
      else if (p.indexOf('file:/') === 0) p = p.substring(6);
      else p = p.substring(5);
      p = p.split('\\').join('/');
      if (/^\/[A-Za-z]:/.test(p)) p = p.substring(1);
      el.setAttribute(attr, '/serve-file?path=' + encodeURIComponent(p) + '&inline=1');
    }
  }
  __rewriteFileUris();
  var __mut = new MutationObserver(function () { __rewriteFileUris(document); });
  __mut.observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['src', 'href'] });
  window.addEventListener('load', function () { __rewriteFileUris(document); });
})();
