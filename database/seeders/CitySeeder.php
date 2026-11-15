<?php

namespace Database\Seeders;

use App\Models\City;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class CitySeeder extends Seeder
{
    public function run(): void
    {
        $cities = [
            ['Mumbai', 'Maharashtra', 'MH'], ['Delhi', 'Delhi', 'DL'], ['Bengaluru', 'Karnataka', 'KA'],
            ['Hyderabad', 'Telangana', 'TS'], ['Chennai', 'Tamil Nadu', 'TN'], ['Kolkata', 'West Bengal', 'WB'],
            ['Pune', 'Maharashtra', 'MH'], ['Ahmedabad', 'Gujarat', 'GJ'], ['Surat', 'Gujarat', 'GJ'],
            ['Jaipur', 'Rajasthan', 'RJ'], ['Lucknow', 'Uttar Pradesh', 'UP'], ['Kanpur', 'Uttar Pradesh', 'UP'],
            ['Nagpur', 'Maharashtra', 'MH'], ['Indore', 'Madhya Pradesh', 'MP'], ['Bhopal', 'Madhya Pradesh', 'MP'],
            ['Patna', 'Bihar', 'BR'], ['Ranchi', 'Jharkhand', 'JH'], ['Bhubaneswar', 'Odisha', 'OD'],
            ['Guwahati', 'Assam', 'AS'], ['Dehradun', 'Uttarakhand', 'UK'], ['Chandigarh', 'Chandigarh', 'CH'],
            ['Srinagar', 'Jammu and Kashmir', 'JK'], ['Jammu', 'Jammu and Kashmir', 'JK'],
            ['Ludhiana', 'Punjab', 'PB'], ['Amritsar', 'Punjab', 'PB'], ['Raipur', 'Chhattisgarh', 'CG'],
            ['Visakhapatnam', 'Andhra Pradesh', 'AP'], ['Vijayawada', 'Andhra Pradesh', 'AP'],
            ['Coimbatore', 'Tamil Nadu', 'TN'], ['Madurai', 'Tamil Nadu', 'TN'], ['Mysuru', 'Karnataka', 'KA'],
            ['Mangaluru', 'Karnataka', 'KA'], ['Panaji', 'Goa', 'GA'], ['Agra', 'Uttar Pradesh', 'UP'],
            ['Varanasi', 'Uttar Pradesh', 'UP'], ['Noida', 'Uttar Pradesh', 'UP'], ['Gurugram', 'Haryana', 'HR'],
            ['Thiruvananthapuram', 'Kerala', 'KL'], ['Kollam', 'Kerala', 'KL'], ['Pathanamthitta', 'Kerala', 'KL'],
            ['Alappuzha', 'Kerala', 'KL'], ['Kottayam', 'Kerala', 'KL'], ['Painavu', 'Kerala', 'KL'],
            ['Kochi', 'Kerala', 'KL'], ['Kakkanad', 'Kerala', 'KL'], ['Thrissur', 'Kerala', 'KL'], ['Palakkad', 'Kerala', 'KL'],
            ['Malappuram', 'Kerala', 'KL'], ['Kozhikode', 'Kerala', 'KL'], ['Kalpetta', 'Kerala', 'KL'],
            ['Kannur', 'Kerala', 'KL'], ['Kasaragod', 'Kerala', 'KL'],
        ];

        foreach ($cities as $index => [$name, $state, $stateCode]) {
            $slug = $name === 'Kochi' ? 'kochi' : Str::slug($name.'-'.$stateCode);
            City::withTrashed()->firstOrCreate(
                ['name' => $name, 'state_code' => $stateCode],
                [
                    'slug' => $slug,
                    'name' => $name,
                    'state' => $state,
                    'state_code' => $stateCode,
                    'is_active' => true,
                    'sort_order' => $name === 'Kochi' ? 0 : $index + 1,
                ],
            );
        }
    }
}
