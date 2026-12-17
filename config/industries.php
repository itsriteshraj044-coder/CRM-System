<?php
/**
 * Built-in industry templates. Seeded into `industry_templates` (super admin can edit / clone them
 * afterwards in the UI). Applying a template to an organization creates its lead statuses, sources,
 * pipelines + stages, custom fields, products, dashboard widgets and starter workflows.
 *
 * Workflow references use slugs (status:interested, role:sales-manager) resolved at apply time.
 */

$statuses = [
    ['New', '#3b82f6', ['default' => true]],
    ['Contacted', '#06b6d4'],
    ['Qualified', '#8b5cf6'],
    ['Interested', '#a855f7'],
    ['Follow-up', '#f59e0b'],
    ['Proposal Sent', '#6366f1'],
    ['Negotiation', '#ec4899'],
    ['Converted', '#10b981', ['won' => true]],
    ['Lost', '#ef4444', ['lost' => true]],
];

$sources = ['Facebook Ads', 'Instagram Ads', 'Website', 'Referral', 'Walk-in', 'Phone Call', 'Email Campaign', 'Google Ads', 'WhatsApp', 'Manual Entry', 'CSV Import', 'API'];

$widgets = ['kpi_total_leads', 'kpi_new_today', 'kpi_conversion', 'kpi_pipeline_value', 'leads_trend', 'leads_by_source', 'leads_by_status', 'meta_platform_split', 'my_tasks', 'recent_leads', 'top_performers', 'upcoming_followups'];

$baseWorkflows = [
    [
        'name' => 'New Meta lead → assign & create call task',
        'trigger' => 'lead.meta_received',
        'conditions' => [],
        'actions' => [
            ['type' => 'assign_lead', 'method' => 'rules'],
            ['type' => 'create_task', 'title' => 'Call {{lead.full_name}} ({{lead.source}})', 'task_type' => 'call', 'due_minutes' => 15, 'assign_to' => 'owner', 'priority' => 'high'],
        ],
    ],
    [
        'name' => 'Lead not contacted in 30 minutes → alert sales manager',
        'trigger' => 'lead.not_contacted',
        'trigger_config' => ['minutes' => 30],
        'conditions' => [],
        'actions' => [
            ['type' => 'notify_role', 'role' => 'sales-manager', 'title' => 'Uncontacted lead: {{lead.full_name}}', 'body' => 'Assigned to {{lead.owner_name}} {{lead.age}} ago and still not contacted.'],
        ],
    ],
    [
        'name' => 'Follow-up date reached → remind owner',
        'trigger' => 'lead.follow_up_due',
        'conditions' => [],
        'actions' => [
            ['type' => 'notify_owner', 'title' => 'Follow-up due: {{lead.full_name}}', 'body' => 'Scheduled follow-up for {{lead.full_name}} ({{lead.phone}}) is due now.'],
        ],
    ],
    [
        'name' => 'Lead won → create customer',
        'trigger' => 'lead.status_changed',
        'conditions' => [['field' => 'status', 'operator' => 'equals', 'value' => 'status:won']],
        'actions' => [['type' => 'convert_lead']],
    ],
];

$t = static fn (array $extra) => $extra + [
    'statuses' => $statuses, 'sources' => $sources, 'widgets' => $widgets, 'workflows' => $baseWorkflows,
    'products' => [], 'custom_fields' => [],
    'reports' => ['leads_by_source', 'leads_by_status', 'campaign_performance', 'form_performance', 'employee_performance', 'conversion_funnel', 'pipeline_value', 'revenue', 'followup_performance', 'lost_reasons'],
];

return [
    'real-estate' => $t([
        'name' => 'Real Estate CRM', 'icon' => 'building-2',
        'products' => [['Apartment / Flat', 'Residential'], ['Villa / Independent House', 'Residential'], ['Plot / Land', 'Land'], ['Office Space', 'Commercial'], ['Retail Shop', 'Commercial']],
        'description' => 'Property inquiries, site visits, bookings and channel partner tracking.',
        'statuses' => [
            ['New Inquiry', '#3b82f6', ['default' => true]], ['Contacted', '#06b6d4'], ['Site Visit Scheduled', '#8b5cf6'],
            ['Site Visit Done', '#a855f7'], ['Follow-up', '#f59e0b'], ['Negotiation', '#ec4899'], ['Booked', '#10b981', ['won' => true]], ['Lost', '#ef4444', ['lost' => true]],
        ],
        'sources' => ['Facebook Ads', 'Instagram Ads', '99acres', 'MagicBricks', 'Housing.com', 'Website', 'Channel Partner', 'Walk-in', 'Referral', 'Hoarding', 'Manual Entry', 'CSV Import', 'API'],
        'pipelines' => [['name' => 'Property Sales', 'stages' => [['Inquiry', 10], ['Site Visit', 30], ['Shortlisted', 50], ['Negotiation', 70], ['Token Paid', 90], ['Booked', 100, 'won'], ['Lost', 0, 'lost']]]],
        'custom_fields' => [
            'lead' => [
                ['Property Type', 'property_type', 'select', ['Apartment', 'Villa', 'Plot', 'Commercial', 'Office Space']],
                ['Budget', 'budget', 'currency'], ['Preferred Location', 'preferred_location', 'text'],
                ['BHK / Size', 'bhk', 'select', ['1 BHK', '2 BHK', '3 BHK', '4 BHK', '5+ BHK', 'N/A']],
                ['Purpose', 'purpose', 'select', ['Self Use', 'Investment']], ['Site Visit Date', 'site_visit_date', 'date'],
                ['Home Loan Required', 'home_loan', 'checkbox'],
            ],
            'deal' => [['Unit Number', 'unit_number', 'text'], ['Tower / Block', 'tower', 'text'], ['Carpet Area (sq ft)', 'carpet_area', 'number']],
        ],
    ]),
    'education' => $t([
        'name' => 'Education & Institute CRM', 'icon' => 'graduation-cap',
        'products' => [['Degree Programme', 'Courses'], ['Diploma / Certificate', 'Courses'], ['Online Course', 'Courses'], ['Coaching / Test Prep', 'Coaching'], ['Admission Counselling', 'Services']],
        'description' => 'Student enquiries, counselling, admissions and fee follow-ups.',
        'statuses' => [
            ['New Enquiry', '#3b82f6', ['default' => true]], ['Counselling Scheduled', '#06b6d4'], ['Counselled', '#8b5cf6'], ['Application Submitted', '#a855f7'],
            ['Follow-up', '#f59e0b'], ['Fee Pending', '#ec4899'], ['Enrolled', '#10b981', ['won' => true]], ['Not Interested', '#ef4444', ['lost' => true]],
        ],
        'sources' => ['Facebook Ads', 'Instagram Ads', 'Google Ads', 'Website', 'Education Fair', 'Shiksha', 'Referral', 'Walk-in', 'Seminar', 'Manual Entry', 'CSV Import', 'API'],
        'pipelines' => [['name' => 'Admissions', 'stages' => [['Enquiry', 10], ['Counselling', 30], ['Application', 50], ['Document Verification', 70], ['Fee Payment', 90], ['Enrolled', 100, 'won'], ['Dropped', 0, 'lost']]]],
        'custom_fields' => [
            'lead' => [
                ['Course Interested', 'course', 'text'], ['Highest Qualification', 'qualification', 'select', ['10th', '12th', 'Diploma', 'Graduate', 'Post Graduate']],
                ['Batch / Intake', 'intake', 'text'], ['Mode', 'mode', 'select', ['Online', 'Offline', 'Hybrid']],
                ['Parent Name', 'parent_name', 'text'], ['Parent Phone', 'parent_phone', 'phone'], ['Counselling Date', 'counselling_date', 'date'],
            ],
        ],
    ]),
    'digital-marketing' => $t([
        'name' => 'Digital Marketing Agency CRM', 'icon' => 'megaphone',
        'description' => 'Client acquisition for SEO, ads, social and web services with proposals and retainers.',
        'sources' => ['Facebook Ads', 'Instagram Ads', 'LinkedIn', 'Website', 'Clutch', 'Upwork', 'Referral', 'Cold Outreach', 'Webinar', 'Manual Entry', 'CSV Import', 'API'],
        'pipelines' => [['name' => 'Client Acquisition', 'stages' => [['Discovery', 10], ['Audit Shared', 25], ['Proposal Sent', 50], ['Negotiation', 70], ['Contract Sent', 85], ['Won', 100, 'won'], ['Lost', 0, 'lost']]]],
        'products' => [['SEO Retainer', 'Services'], ['Performance Marketing', 'Services'], ['Social Media Management', 'Services'], ['Website Development', 'Projects'], ['Branding', 'Projects']],
        'custom_fields' => [
            'lead' => [
                ['Services Needed', 'services', 'multiselect', ['SEO', 'Google Ads', 'Meta Ads', 'Social Media', 'Website', 'Branding', 'Content']],
                ['Monthly Budget', 'monthly_budget', 'currency'], ['Website', 'website', 'url'], ['Business Type', 'business_type', 'text'],
            ],
            'deal' => [['Retainer Months', 'retainer_months', 'number'], ['Contract Type', 'contract_type', 'select', ['Retainer', 'One-time Project']]],
        ],
    ]),
    'automobile' => $t([
        'name' => 'Automobile & Car Dealership CRM', 'icon' => 'car',
        'products' => [['New Car', 'Vehicles'], ['Used Car', 'Vehicles'], ['Two-wheeler', 'Vehicles'], ['Service Package', 'After-sales'], ['Extended Warranty', 'After-sales']],
        'description' => 'Test drives, vehicle enquiries, finance, exchange and deliveries.',
        'statuses' => [
            ['New Enquiry', '#3b82f6', ['default' => true]], ['Contacted', '#06b6d4'], ['Test Drive Scheduled', '#8b5cf6'], ['Test Drive Done', '#a855f7'],
            ['Quotation Sent', '#6366f1'], ['Finance Processing', '#f59e0b'], ['Booked', '#10b981', ['won' => true]], ['Lost', '#ef4444', ['lost' => true]],
        ],
        'sources' => ['Facebook Ads', 'Instagram Ads', 'CarDekho', 'CarWale', 'OLX', 'Website', 'Walk-in', 'Referral', 'Exchange Mela', 'Manual Entry', 'CSV Import', 'API'],
        'pipelines' => [['name' => 'Vehicle Sales', 'stages' => [['Enquiry', 10], ['Test Drive', 35], ['Quotation', 55], ['Finance', 75], ['Booking', 90], ['Delivered', 100, 'won'], ['Lost', 0, 'lost']]]],
        'custom_fields' => [
            'lead' => [
                ['Model Interested', 'model', 'text'], ['Variant', 'variant', 'text'], ['Fuel Type', 'fuel_type', 'select', ['Petrol', 'Diesel', 'CNG', 'Electric', 'Hybrid']],
                ['Exchange Vehicle', 'exchange', 'checkbox'], ['Finance Required', 'finance', 'checkbox'], ['Test Drive Date', 'test_drive_date', 'date'],
                ['Purchase Timeline', 'timeline', 'select', ['Immediately', 'Within 1 month', '1-3 months', '3+ months']],
            ],
        ],
    ]),
    'finance-loan' => $t([
        'name' => 'Finance & Loan CRM', 'icon' => 'landmark',
        'description' => 'Loan applications, document collection, credit checks and disbursal.',
        'statuses' => [
            ['New Application', '#3b82f6', ['default' => true]], ['Contacted', '#06b6d4'], ['Documents Pending', '#f59e0b'], ['Documents Received', '#8b5cf6'],
            ['Under Review', '#6366f1'], ['Approved', '#14b8a6'], ['Disbursed', '#10b981', ['won' => true]], ['Rejected', '#ef4444', ['lost' => true]],
        ],
        'sources' => ['Facebook Ads', 'Instagram Ads', 'Website', 'DSA / Agent', 'Paisabazaar', 'BankBazaar', 'Referral', 'Walk-in', 'Manual Entry', 'CSV Import', 'API'],
        'pipelines' => [['name' => 'Loan Processing', 'stages' => [['Lead', 10], ['Documentation', 30], ['Credit Check', 50], ['Sanctioned', 80], ['Disbursed', 100, 'won'], ['Rejected', 0, 'lost']]]],
        'products' => [['Home Loan', 'Loans'], ['Personal Loan', 'Loans'], ['Business Loan', 'Loans'], ['Loan Against Property', 'Loans'], ['Car Loan', 'Loans']],
        'custom_fields' => [
            'lead' => [
                ['Loan Type', 'loan_type', 'select', ['Home', 'Personal', 'Business', 'LAP', 'Vehicle', 'Education']], ['Loan Amount', 'loan_amount', 'currency'],
                ['Monthly Income', 'monthly_income', 'currency'], ['Employment Type', 'employment_type', 'select', ['Salaried', 'Self-employed', 'Business Owner']],
                ['Credit Score', 'credit_score', 'number'], ['Existing EMIs', 'existing_emi', 'currency'],
            ],
        ],
    ]),
    'healthcare' => $t([
        'name' => 'Healthcare CRM', 'icon' => 'heart-pulse',
        'products' => [['Consultation', 'OPD'], ['Diagnostic Test', 'Diagnostics'], ['Health Check-up Package', 'Packages'], ['Surgery / Procedure', 'IPD'], ['Follow-up Visit', 'OPD']],
        'description' => 'Patient enquiries, appointments, treatments and follow-up care.',
        'statuses' => [
            ['New Enquiry', '#3b82f6', ['default' => true]], ['Contacted', '#06b6d4'], ['Appointment Booked', '#8b5cf6'], ['Consulted', '#a855f7'],
            ['Treatment Planned', '#6366f1'], ['Follow-up', '#f59e0b'], ['Treated', '#10b981', ['won' => true]], ['Not Converted', '#ef4444', ['lost' => true]],
        ],
        'sources' => ['Facebook Ads', 'Instagram Ads', 'Google Ads', 'Practo', 'Website', 'Doctor Referral', 'Walk-in', 'Health Camp', 'Manual Entry', 'CSV Import', 'API'],
        'pipelines' => [['name' => 'Patient Journey', 'stages' => [['Enquiry', 10], ['Appointment', 35], ['Consultation', 60], ['Treatment', 85], ['Completed', 100, 'won'], ['Dropped', 0, 'lost']]]],
        'custom_fields' => [
            'lead' => [
                ['Department / Speciality', 'speciality', 'text'], ['Symptoms / Concern', 'concern', 'textarea'], ['Preferred Doctor', 'doctor', 'text'],
                ['Appointment Date', 'appointment_date', 'date'], ['Age', 'age', 'number'], ['Gender', 'gender', 'select', ['Female', 'Male', 'Other']],
                ['Insurance Provider', 'insurance', 'text'],
            ],
        ],
    ]),
    'ecommerce' => $t([
        'name' => 'E-commerce CRM', 'icon' => 'shopping-cart',
        'products' => [['Standard Order', 'Orders'], ['Bulk / Wholesale Order', 'Orders'], ['Subscription Box', 'Subscriptions'], ['Gift Card', 'Other']],
        'description' => 'Wholesale / B2B buyers, abandoned enquiries, repeat customers and VIP segments.',
        'sources' => ['Facebook Ads', 'Instagram Ads', 'Website', 'Marketplace', 'WhatsApp', 'Influencer', 'Google Ads', 'Email Campaign', 'Manual Entry', 'CSV Import', 'API'],
        'pipelines' => [['name' => 'Bulk Orders', 'stages' => [['Enquiry', 10], ['Catalogue Shared', 30], ['Quotation', 55], ['Sample Sent', 75], ['Order Placed', 100, 'won'], ['Lost', 0, 'lost']]]],
        'custom_fields' => [
            'lead' => [['Product Category', 'category', 'text'], ['Order Quantity', 'quantity', 'number'], ['Cart Value', 'cart_value', 'currency'], ['Coupon Code', 'coupon', 'text']],
            'customer' => [['Total Orders', 'total_orders', 'number'], ['Segment', 'segment', 'select', ['New', 'Repeat', 'VIP', 'At Risk']]],
        ],
    ]),
    'travel' => $t([
        'name' => 'Travel & Tourism CRM', 'icon' => 'plane',
        'products' => [['Domestic Holiday Package', 'Packages'], ['International Holiday Package', 'Packages'], ['Flight Booking', 'Bookings'], ['Hotel Booking', 'Bookings'], ['Visa Assistance', 'Services']],
        'description' => 'Holiday packages, itineraries, quotations and bookings.',
        'statuses' => [
            ['New Enquiry', '#3b82f6', ['default' => true]], ['Contacted', '#06b6d4'], ['Itinerary Shared', '#8b5cf6'], ['Quotation Sent', '#6366f1'],
            ['Follow-up', '#f59e0b'], ['Negotiation', '#ec4899'], ['Booked', '#10b981', ['won' => true]], ['Lost', '#ef4444', ['lost' => true]],
        ],
        'sources' => ['Facebook Ads', 'Instagram Ads', 'Website', 'Google Ads', 'TripAdvisor', 'Referral', 'Walk-in', 'WhatsApp', 'Manual Entry', 'CSV Import', 'API'],
        'pipelines' => [['name' => 'Package Bookings', 'stages' => [['Enquiry', 10], ['Itinerary', 30], ['Quotation', 50], ['Advance Paid', 80], ['Confirmed', 100, 'won'], ['Lost', 0, 'lost']]]],
        'custom_fields' => [
            'lead' => [
                ['Destination', 'destination', 'text'], ['Travel Date', 'travel_date', 'date'], ['Number of Travellers', 'travellers', 'number'],
                ['Trip Duration (nights)', 'nights', 'number'], ['Budget per Person', 'budget_pp', 'currency'],
                ['Package Type', 'package_type', 'select', ['Honeymoon', 'Family', 'Group', 'Corporate', 'Solo', 'Pilgrimage']],
            ],
        ],
    ]),
    'insurance' => $t([
        'name' => 'Insurance CRM', 'icon' => 'shield-check',
        'description' => 'Policy enquiries, quotes, underwriting, issuance and renewals.',
        'statuses' => [
            ['New Lead', '#3b82f6', ['default' => true]], ['Contacted', '#06b6d4'], ['Needs Analysis', '#8b5cf6'], ['Quote Shared', '#6366f1'],
            ['Follow-up', '#f59e0b'], ['Proposal Submitted', '#ec4899'], ['Policy Issued', '#10b981', ['won' => true]], ['Lost', '#ef4444', ['lost' => true]],
        ],
        'sources' => ['Facebook Ads', 'Instagram Ads', 'Website', 'PolicyBazaar', 'Agent / POSP', 'Referral', 'Renewal', 'Manual Entry', 'CSV Import', 'API'],
        'pipelines' => [['name' => 'Policy Sales', 'stages' => [['Lead', 10], ['Needs Analysis', 30], ['Quotation', 50], ['Proposal', 70], ['Underwriting', 85], ['Issued', 100, 'won'], ['Lost', 0, 'lost']]]],
        'products' => [['Term Life', 'Life'], ['Health Insurance', 'Health'], ['Motor Insurance', 'General'], ['Travel Insurance', 'General'], ['ULIP', 'Investment']],
        'custom_fields' => [
            'lead' => [
                ['Insurance Type', 'insurance_type', 'select', ['Life', 'Health', 'Motor', 'Travel', 'Home', 'Business']], ['Sum Assured', 'sum_assured', 'currency'],
                ['Date of Birth', 'dob', 'date'], ['Existing Policy Expiry', 'policy_expiry', 'date'], ['Smoker', 'smoker', 'checkbox'],
            ],
        ],
    ]),
    'recruitment' => $t([
        'name' => 'Recruitment CRM', 'icon' => 'briefcase',
        'products' => [['Permanent Placement', 'Hiring'], ['Contract Staffing', 'Staffing'], ['Executive Search', 'Hiring'], ['Bulk / Volume Hiring', 'Hiring']],
        'description' => 'Candidates and client requirements through screening, interviews and placement.',
        'statuses' => [
            ['New Candidate', '#3b82f6', ['default' => true]], ['Screening', '#06b6d4'], ['Shortlisted', '#8b5cf6'], ['Interview Scheduled', '#6366f1'],
            ['Interviewed', '#a855f7'], ['Offer Made', '#ec4899'], ['Placed', '#10b981', ['won' => true]], ['Rejected', '#ef4444', ['lost' => true]],
        ],
        'sources' => ['Facebook Ads', 'Instagram Ads', 'LinkedIn', 'Naukri', 'Indeed', 'Website', 'Referral', 'Job Fair', 'Manual Entry', 'CSV Import', 'API'],
        'pipelines' => [['name' => 'Placements', 'stages' => [['Requirement', 10], ['Sourcing', 25], ['Interviews', 50], ['Offer', 80], ['Joined', 100, 'won'], ['Closed - Lost', 0, 'lost']]]],
        'custom_fields' => [
            'lead' => [
                ['Position Applied', 'position', 'text'], ['Total Experience (yrs)', 'experience', 'number'], ['Current CTC', 'current_ctc', 'currency'],
                ['Expected CTC', 'expected_ctc', 'currency'], ['Notice Period (days)', 'notice_period', 'number'], ['Key Skills', 'skills', 'textarea'],
            ],
        ],
    ]),
    'b2b-sales' => $t([
        'name' => 'B2B Sales CRM', 'icon' => 'handshake',
        'products' => [['Product Licence', 'Products'], ['Annual Contract', 'Contracts'], ['Professional Services', 'Services'], ['Support Plan', 'Services']],
        'description' => 'Account-based selling with MQL → SQL qualification and multi-stage deals.',
        'sources' => ['Facebook Ads', 'Instagram Ads', 'LinkedIn', 'Website', 'Trade Show', 'Cold Outreach', 'Partner', 'Referral', 'Webinar', 'Manual Entry', 'CSV Import', 'API'],
        'pipelines' => [['name' => 'B2B Sales', 'stages' => [['Prospecting', 10], ['Qualification', 25], ['Demo', 40], ['Proposal', 60], ['Negotiation', 80], ['Closed Won', 100, 'won'], ['Closed Lost', 0, 'lost']]]],
        'custom_fields' => [
            'lead' => [
                ['Company Size', 'company_size', 'select', ['1-10', '11-50', '51-200', '201-1000', '1000+']], ['Annual Budget', 'annual_budget', 'currency'],
                ['Decision Maker', 'decision_maker', 'checkbox'], ['Purchase Timeline', 'timeline', 'select', ['This quarter', 'Next quarter', 'This year', 'Exploring']],
            ],
            'company' => [['Account Tier', 'tier', 'select', ['Strategic', 'Enterprise', 'Mid-market', 'SMB']]],
        ],
    ]),
    'it-software' => $t([
        'name' => 'IT & Software Company CRM', 'icon' => 'laptop',
        'description' => 'SaaS trials, demos, custom development projects and license renewals.',
        'sources' => ['Facebook Ads', 'Instagram Ads', 'Website', 'Product Hunt', 'G2 / Capterra', 'LinkedIn', 'Free Trial', 'Partner', 'Referral', 'Manual Entry', 'CSV Import', 'API'],
        'pipelines' => [
            ['name' => 'SaaS Sales', 'stages' => [['Trial Started', 10], ['Demo', 30], ['Evaluation', 50], ['Proposal', 70], ['Negotiation', 85], ['Closed Won', 100, 'won'], ['Closed Lost', 0, 'lost']]],
            ['name' => 'Custom Projects', 'stages' => [['Requirement', 10], ['Scoping', 30], ['Estimate Sent', 55], ['SOW Review', 80], ['Signed', 100, 'won'], ['Lost', 0, 'lost']]],
        ],
        'products' => [['SaaS Subscription', 'Software'], ['Custom Development', 'Services'], ['Support & Maintenance', 'Services'], ['Implementation', 'Services']],
        'custom_fields' => [
            'lead' => [
                ['Requirement Type', 'requirement', 'select', ['SaaS', 'Web App', 'Mobile App', 'ERP / CRM', 'Cloud / DevOps', 'Other']],
                ['Number of Seats', 'seats', 'number'], ['Tech Stack', 'tech_stack', 'text'], ['Project Budget', 'project_budget', 'currency'],
            ],
            'deal' => [['Contract Length (months)', 'contract_months', 'number'], ['MRR', 'mrr', 'currency']],
        ],
    ]),
];
