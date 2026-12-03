<?php

namespace App\Services\DemoCompany;

/**
 * Names for the SQUAD Demo company. People have common Egyptian names; companies are invented,
 * so the demo never shows a debt or a cheque against a real business. Banks come from the
 * system's own bank list.
 */
final class DemoNames
{
    public const CUSTOMERS = [
        'Nile Valley Contracting', 'Delta Steel Fabrication', 'Cairo Gate Developments', 'Pharos Medical Supplies',
        'Red Sea Resorts Management', 'Sinai Stone Industries', 'Upper Egypt Agro Trading', 'New Capital Smart Buildings',
        'Alex Port Logistics', 'Mokattam Engineering Group', 'Giza Plateau Hospitality', 'Suez Canal Marine Services',
        'Fayoum Solar Farms', 'Heliopolis Retail Group', 'Damietta Furniture Works', 'Aswan Granite & Marble',
        'Mansoura Food Industries', 'Tanta Textile Mills', 'Ain Sokhna Industrial Park', 'Zamalek Interiors',
        'Obour Pharma Distribution', '6th of October Data Centers', 'Maadi Tech Hub', 'Port Said Cold Stores',
        'Ismailia Agri Exports', 'Luxor Heritage Tours', 'Hurghada Diving Centers', 'Sheikh Zayed Clinics',
        'Badr City Packaging', 'Sadat City Plastics', 'Beni Suef Cement Traders', 'Minya Cotton Ginning',
        'Qena Sugar Works', 'Matrouh Coastal Villages', 'Nasr City Mall Operators', 'Rehab Facility Services',
        'Shorouk Schools Network', 'Tenth of Ramadan Auto Parts', 'Borg El Arab Ceramics', 'New Mansoura University Projects',
        'Kafr El Sheikh Fisheries', 'Sohag Brick Factories',
    ];

    public const SUPPLIERS = [
        'Pyramids Cement Supply', 'Golden Wire Cables', 'Al Nour Electrical Trading', 'Misr Ready Mix Concrete',
        'Canal Pipes & Fittings', 'United HVAC Systems', 'Horus IT Solutions', 'Atlas Heavy Equipment Rental',
        'Sphinx Office Furniture', 'Eastern Paints Distribution', 'Lotus Security Services', 'Blue Nile Transport Co.',
        'Prime Aluminium Profiles', 'Royal Glass Works', 'Cairo Fuel Stations', 'Delta Printing House',
        'Al Safwa Catering', 'Orbit Telecom Services', 'Green Line Waste Management', 'Masters Elevators',
        'Smart Lighting Egypt', 'Falcon Steel Rebar', 'Ocean Freight Forwarders', 'Elite Insurance Brokers',
        'Pioneer Generators', 'Star Plumbing Supplies', 'Modern Lab Equipment', 'Tech Valley Software',
        'Al Amal Cleaning Services', 'Universal Spare Parts', 'Crystal Water Treatment', 'Summit Scaffolding',
    ];

    public const EMPLOYEES = [
        'Ahmed Hassan Ali', 'Mohamed Abdel Rahman', 'Mostafa Ibrahim', 'Omar Khaled Said', 'Youssef Adel',
        'Karim Samir', 'Sara Mahmoud', 'Nour El Din Fathy', 'Hany Mohsen', 'Mona Ashraf', 'Tarek Fawzy',
        'Rania Gamal', 'Amr Salah', 'Dina Hesham',
    ];

    public const SHAREHOLDERS = ['Hossam El Sayed', 'Walid Farouk', 'Hala Mansour', 'Sherif Nabil'];

    public const SUBSIDIARIES = ['SQUAD Trading', 'SQUAD Facility Management', 'SQUAD Engineering Services', 'SQUAD Logistics', 'SQUAD Digital'];

    public const OTHER_PARTNERS = ['Cairo Chamber of Commerce', 'Landlord - Smart Village Offices', 'Engineers Syndicate', 'Al Ahly Sporting Club', 'Legal Advisor - Office of Mahdy & Partners', 'Auditor - Hassan & Co.'];

    public const SALES_PERSONS = ['Ahmed Hassan Ali', 'Mohamed Abdel Rahman', 'Sara Mahmoud', 'Karim Samir', 'Mona Ashraf'];

    public const SALES_CHANNELS = ['Direct Sales', 'Tenders', 'Distributors', 'Online'];

    public const BUSINESS_UNITS = ['Construction', 'Facility Management', 'Trading', 'Technology Solutions'];

    public const BUSINESS_SECTORS = ['Real Estate', 'Healthcare', 'Hospitality', 'Industrial', 'Government', 'Education'];

    public const PROJECTS = [
        'New Capital Office Tower', 'El Alamein Beach Resort', 'Sokhna Logistics Hub', 'October Data Center Phase 2',
        'Heliopolis Mall Renovation', 'Mansoura Hospital Extension', 'Zayed Smart Villas', 'Port Said Cold Chain',
        'Aswan Solar Park', 'Maadi Tech Campus', 'Rehab Schools Fit-Out', 'Luxor Hotel Upgrade', 'Obour Warehouse',
        'Tenth of Ramadan Factory', 'Damietta Port Yard',
    ];

    /** Expense category => its items. */
    public const EXPENSE_CATEGORIES = [
        'Salaries & Wages' => ['Monthly Salaries', 'Overtime', 'Bonuses', 'Social Insurance Share'],
        'Rent & Utilities' => ['Office Rent', 'Electricity', 'Water', 'Internet & Telephone'],
        'Transportation' => ['Fuel', 'Car Maintenance', 'Travel Tickets', 'Courier'],
        'Office Expenses' => ['Stationery', 'Printing', 'Cleaning Supplies', 'Hospitality'],
        'Professional Fees' => ['Legal Fees', 'Audit Fees', 'Consulting Fees'],
        'Marketing' => ['Advertising', 'Exhibitions', 'Sponsorships'],
        'Bank Charges' => ['Account Fees', 'Transfer Fees', 'Cheque Book Fees'],
        'Government Fees' => ['Licenses', 'Commercial Register', 'Stamp Fees'],
    ];

    public const DEDUCTIONS = ['Withholding Tax 1%', 'Stamp Duty', 'Retention 5%', 'Engineers Syndicate Fee', 'Late Delivery Penalty'];

    /** The safes of the company: the head office one in each currency, and two more EGP ones at the branch and the site. */
    public const SAFES = [
        ['name' => 'Head Office Safe - EGP', 'currency' => 'EGP'],
        ['name' => 'Head Office Safe - USD', 'currency' => 'USD'],
        ['name' => 'Head Office Safe - EURO', 'currency' => 'EURO'],
        ['name' => 'Alexandria Branch Safe - EGP', 'currency' => 'EGP'],
        ['name' => 'Site Petty Cash - EGP', 'currency' => 'EGP'],
    ];
}
