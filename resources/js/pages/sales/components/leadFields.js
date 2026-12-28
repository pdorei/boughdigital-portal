import { AtSign, Building2, CircleDollarSign, FileText, Globe2, Link2, MapPin, Phone, Search, User } from 'lucide-react';

export function leadFields(lead, choices) {
    return [
        { name: 'company', label: 'Company', icon: Building2, value: lead.company, required: true, half: true },
        { name: 'website', label: 'Website', icon: Globe2, value: lead.website, half: true },
        { name: 'contact_name', label: 'Contact', icon: User, value: lead.contact_name, half: true },
        { name: 'email', label: 'Email', type: 'email', icon: AtSign, value: lead.email, half: true },
        { name: 'email_source', label: 'Where did this address come from?', type: 'select', value: '', half: true, options: [{ value: '', label: lead.email ? `Not changed (${lead.email_source_label || 'Unknown'})` : 'Choose when you enter an address' }, ...choices.email_sources] },
        { name: 'email_source_note', label: 'Details of the source', icon: FileText, value: '', maxLength: 200, half: true, placeholder: 'For example: name of the list' },
        { name: 'phone', label: 'Phone', icon: Phone, value: lead.phone, half: true },
        { name: 'contact_form_url', label: 'Contact form', icon: Link2, value: lead.contact_form_url, half: true },
        { name: 'industry', label: 'Industry', icon: Building2, value: lead.industry, half: true },
        { name: 'city', label: 'City', icon: MapPin, value: lead.city, half: true },
        { name: 'country', label: 'Country', icon: MapPin, value: lead.country, half: true },
        { name: 'sales_type_id', label: 'Sales type', type: 'select', value: lead.sales_type_id, options: [{ value: '', label: 'Not set' }, ...choices.types.filter((type) => type.active || type.value === lead.sales_type_id)], half: true },
        { name: 'owner_id', label: 'Owner', type: 'select', value: lead.owner_id, options: [{ value: '', label: 'Unassigned' }, ...choices.owners], half: true },
        { name: 'monthly_value', label: 'Monthly value (AUD)', type: 'number', min: 0, step: '0.01', icon: CircleDollarSign, value: lead.monthly_value, half: true },
        { name: 'organic_traffic', label: 'Organic traffic', type: 'number', min: 0, icon: Search, value: lead.organic_traffic, half: true },
        { name: 'organic_keywords', label: 'Organic keywords', type: 'number', min: 0, icon: Search, value: lead.organic_keywords, half: true },
        { name: 'keyword_gap', label: 'Keyword gap', type: 'number', min: 0, icon: Search, value: lead.keyword_gap, half: true },
        { name: 'priority_score', label: 'Priority score', type: 'number', min: 0, max: 1000, icon: Search, value: lead.priority_score, half: true },
        { name: 'notes', label: 'Notes', type: 'textarea', rows: 4, value: lead.notes },
        lead.id && { name: 'follow_ups', label: 'Send automatic follow-ups when they are switched on', type: 'checkbox', value: lead.follow_ups },
    ];
}
