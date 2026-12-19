<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\UserFiles;
use Illuminate\Support\Facades\Auth;
use App\Models\ActionList;
use App\Models\Lookups;
use App\Models\Booking;
use App\Models\Residence;
use App\Models\OnlinePayments;
use Jenssegers\Agent\Agent;
use App\Models\StudentsInfo;
use App\Models\MDAInfo;
use App\Models\BookingPayment;
use App\Models\PropertyPermission;
use DateTime;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use App\Services\AssurityService;
use App\Support\MonthlyPopDocument;

class DocumentsController extends Controller
{
    /** @var AssurityService */
    protected $assurityService;

    public function __construct(AssurityService $assurityService)
    {
        $this->assurityService = $assurityService;
    }

    public function view_document($id)
    {
        $viewer = Auth::user();
        $role = (string) ($viewer->userRole ?? '');
        abort_unless(in_array($role, ['0', '1', '2', '3'], true), 403);

        $file = UserFiles::find($id);
        if (!$file) {
            abort(404, 'Document not found.');
        }
        abort_if($role === '0' && (int) $file->userUid !== (int) $viewer->id, 403);

        // Resolve year deterministically (prefer the file year, then session year, then booking year, then active year).
        $this_year = Lookups::resolveYearForUser((int) $file->userUid, $file->year ?: Session::get('year'));

        // $user = User::where('id', $file->userUid)->first();
        $user = StudentsInfo::where('userUid', $file->userUid)->where('year', $this_year)->first();
        if (!$user) {
            abort(404, 'Student info not found for the selected year.');
        }
        $booking = Booking::where('userId', $file->userUid)->where('year', $this_year)
            ->when($user->bookingId, function ($query, $bookingId) {
                $query->where('id', $bookingId);
            })
            ->first();
        if (!$booking) {
            abort(404, 'Booking not found for the selected year.');
        }
        if ($role !== '0') {
            abort_unless(PropertyPermission::where('userUid', $viewer->id)
                ->where('property', $booking->property)->exists(), 403);

            // A yearless file cannot be attributed to one residence after a move.
            if (empty($file->year)) {
                $hasOtherResidence = Booking::withTrashed()->where('userId', $file->userUid)
                    ->where(function ($query) use ($booking) {
                        $query->whereNull('property')->orWhere('property', '!=', $booking->property);
                    })
                    ->exists();
                abort_if($hasOtherResidence, 403);
            }
        }
        $onlinePayment = OnlinePayments::where('userUid', $file->userUid)->orderBy('created_at', 'desc')->first();
        // $mda_info = MDAInfo::where('userUid', $file->userUid)->where('call_type', '2')->orderBy('created_at', 'desc')->first();
        // if(!empty($mda_info)){

        //     $mdaInfoMsg = json_decode($mda_info->mda_data);
        // }else{
        //    $mdaInfoMsg = (object)[]; 
        // }

        $property = Residence::where('id', $booking->property)->first();
        if (!$property) {
            abort(404, 'Residence not found for this booking.');
        }

        $field = "None";
        $popupTitle = "";
        $doc_approved = 0;

        $user_status = $this->get_user_status($file->fileId, $user, $user);

        $lookups = Lookups::get();

        $agent = new Agent();

        $data = [
            'user' => $user,
            'file' => $file,
            'lookups' => $lookups,
            'popupTitle' => $user_status['typeName'],
            'data_approved' => $user_status['data_approved'],
            'doc_approved' => $user_status['doc_approved'],
            'field_data' => $user_status['field_data'],
            'booking' => $booking,
            'property' => $property,
            'onlinePayment' => $onlinePayment,
            'agent' => $agent,
            // 'mda_info' => $mda_info,
            // 'mdaInfoMsg' => $mdaInfoMsg
        ];

        return view('application.document.view_document', $data);
    }

    public function view_archived_lease_for_action($actionId)
    {
        if (!Auth::check() || !in_array((string) Auth::user()->userRole, ['1', '2', '3'], true)) {
            abort(403, 'You are not authorised to view archived leases.');
        }

        $action = ActionList::find($actionId);
        if (!$action || !$this->isLeaseArchiveAction($action->action)) {
            abort(404, 'Archived lease action not found.');
        }

        $student = StudentsInfo::where('userUid', $action->userUid)
            ->where('year', $action->year)
            ->first();
        $booking = Booking::where('userId', $action->userUid)
            ->where('year', $action->year)
            ->first();

        if (!$student || !$booking || !$this->canViewApplicationProfile($student, $booking)) {
            abort(403, 'You are not authorised to view this archived lease.');
        }

        $file = UserFiles::withTrashed()
            ->where('userUid', $action->userUid)
            ->where('year', $action->year)
            ->where('fileId', 'moveIn')
            ->whereNotNull('deleted_at')
            ->get()
            ->filter(function ($candidate) use ($action) {
                return abs($candidate->deleted_at->getTimestamp() - $action->created_at->getTimestamp()) <= 120;
            })
            ->sortBy(function ($candidate) use ($action) {
                return abs($candidate->deleted_at->getTimestamp() - $action->created_at->getTimestamp());
            })
            ->first();

        $documentUrl = null;
        if ($file && !empty($file->fileUrl)) {
            $relativePath = ltrim(str_replace('\\', '/', $file->fileUrl), '/');
            if ($relativePath !== '' && strpos($relativePath, '..') === false && Storage::disk('public')->exists($relativePath)) {
                $documentUrl = Storage::disk('public')->url($relativePath);
            }
        }

        return view('application.document.view_archived_lease', [
            'action' => $action,
            'file' => $file,
            'documentUrl' => $documentUrl,
        ]);
    }

    public function view_monthly_pop_for_action($actionId)
    {
        if (!Auth::check() || !in_array((string) Auth::user()->userRole, ['1', '2', '3'], true)) {
            abort(403, 'You are not authorised to view Monthly POP documents.');
        }

        $action = ActionList::find($actionId);
        $meta = $action ? ($action->meta ?: []) : [];

        if (!$action || ($meta['type'] ?? null) !== 'monthly_pop') {
            abort(404, 'Monthly POP action not found.');
        }

        $student = StudentsInfo::where('userUid', $action->userUid)
            ->where('year', $action->year)
            ->first();
        $booking = Booking::where('userId', $action->userUid)
            ->where('year', $action->year)
            ->first();

        if (!$student || !$booking || !$this->canViewApplicationProfile($student, $booking)) {
            abort(403, 'You are not authorised to view this Monthly POP document.');
        }

        $file = null;
        if (!empty($meta['user_file_id'])) {
            $file = UserFiles::withTrashed()
                ->where('id', $meta['user_file_id'])
                ->where('userUid', $action->userUid)
                ->where('year', $action->year)
                ->first();
        }

        $documentUrl = null;
        if ($file && !empty($file->fileUrl)) {
            $relativePath = ltrim(str_replace('\\', '/', $file->fileUrl), '/');
            if ($relativePath !== '' && strpos($relativePath, '..') === false && Storage::disk('public')->exists($relativePath)) {
                $documentUrl = Storage::disk('public')->url($relativePath);
            }
        }

        return view('application.document.view_monthly_pop', [
            'action' => $action,
            'file' => $file,
            'documentUrl' => $documentUrl,
            'meta' => $meta,
        ]);
    }

    private function isLeaseArchiveAction($action)
    {
        return strpos($action, 'Application Cancelled') === 0
            || strpos($action, 'Unallocated Bed') === 0;
    }

    private function canViewApplicationProfile(StudentsInfo $student, Booking $booking)
    {
        if ((int) $student->rob_60_cancelled === 1) {
            return true;
        }

        return PropertyPermission::where('userUid', Auth::id())
            ->where('property', $booking->property)
            ->exists();
    }




    // public function edit_data_form($id, $type) {
    //     $user = User::find($id);

    //     $lookups = Lookups::get();

    //     return view('application.document.edit_data', ['user' => $user, 'lookups' => $lookups, 'type' => $type]);
    // }

    function get_user_status($fileType, $user, $student)
    {

        if ($fileType == "proof_of_payment") {
            $typeName = "Booking Fee Proof of Payment";
            $field_data = "fee_approved";
            $field_doc = "rob_10_fee";
        } elseif ($fileType == "copyID") {
            $typeName = "Copy of ID Document";
            $field_data = "id_data_approved";
            $field_doc = "rob_15_id";
        } elseif ($fileType == "studentCard") {
            $typeName = "Copy of Student Card";
            $field_data = "student_card_approved";
            $field_doc = "rob_20_card";
        } elseif ($fileType == "proofRegistration") {
            $typeName = "Proof of Registration";
            $field_data = "registration_approved";
            $field_doc = "rob_25_reg";
        } elseif ($fileType == "bursaryApproval") {
            if ($student->studentType == "NSFAS") {
                $typeName = "NSFAS Approval";
            } else {
                $typeName = "Bursary Approval";
            }
            $field_data = "bursary_approved";
            $field_doc = "rob_30_funds";
        } elseif ($fileType == "bankStatement") {
            $typeName = "Bank Statements";
            $field_data = "bank_approved";
            $field_doc = "rob_30_funds";
        } elseif ($fileType == "moveIn") {
            $typeName = "Lease";
            $field_data = "";
            $field_doc = "rob_55_lease";
        } elseif ($fileType == "assurity_doc") {
            $typeName = "Debt Assurity";
            $field_data = "";
            $field_doc = "rob_65_debt";
        } elseif (MonthlyPopDocument::isMonthlyPop($fileType)) {
            $typeName = MonthlyPopDocument::label($fileType);
            $field_data = "";
            $field_doc = "";
        } else {
            $typeName = strtoupper(str_replace("_", " ", str_replace("other", "other |", $fileType)));
            $field_data = $fileType;
            $field_doc = "rob_45_other";
        }

        $data_approved = 0;
        $doc_approved = 0;

        if (!empty($user)) {
            if (!empty($field_data) && isset($user->{$field_data})) {
                $data_approved = $user->{$field_data};
            }

            if (!empty($field_doc) && isset($user->{$field_doc})) {
                $doc_approved = $user->{$field_doc};
            }
        }

        return [
            'typeName' => $typeName,

            'field_data' => $field_data,
            'field_doc' => $field_doc,

            'data_approved' => $data_approved,
            'doc_approved' => $doc_approved
        ];
    }



    public function edit_data_save(Request $request)
    {
        $this_year = Lookups::resolveYearForUser((int) $request->userUid, Session::get('year'));

        // $oldData = User::where("id", $request->userUid)->first();
        $oldStudentData = StudentsInfo::where('userUid', $request->userUid)->where('year', $this_year)->first();
        $studentTypeChanged = 0;

        if ($request->type == "copyID") {
            $newData = [
                'userFirstName|First Name' => $request->userFirstName,
                'userLastname|Last Name' => $request->userLastname,
                'userDob|Date of Birth' => $request->userDob,
                'userNationality|Nationality' => $request->nationality,
                'userPassport|Passport Number' => $request->userPassport,
                'userId|I.D Number' => $request->userId,
                'gender|Gender' => $request->gender
            ];

            $updateData = [
                'userFirstName' => ucwords(strtolower($request->userFirstName)),
                'userLastname' => ucwords(strtolower($request->userLastname)),
                'userDob' => $request->userDob,
                'userId' => $request->userId,
                'userNationality' => $request->nationality,
                'userPassport' => $request->userPassport,
                'gender' => $request->gender,
            ];
        } elseif ($request->type == "studentCard") {
            $newData = [
                'studentNo|Student Number' => $request->studentNo
            ];

            $updateData = [
                'studentNo' => $request->studentNo
            ];
        } elseif ($request->type == "proof_of_payment") {
            $paymentData = [
                'booking_payment_ref|Payment Reference' => $request->booking_payment_ref,
                'payment_type|Payment Type' => $request->payment_type
            ];

            $updatePaymentData = [
                'booking_payment_ref' => $request->booking_payment_ref,
                'payment_type' => $request->payment_type
            ];

            Booking::where('userId', $request->userUid)->where('year', $this_year)->update($updatePaymentData);
            ActionList::create([
                "userUid" => $request->userUid,
                "action" => "Updated Payment Reference to: " . $request->booking_payment_ref,
                "actionUserUid" => Auth::user()->id,
                "actionUserDisplayName" => Auth::user()->userFirstName,
                "actionUserRole" => Auth::user()->userRole,
                "year" => $this_year,
            ]);
            ActionList::create([
                "userUid" => $request->userUid,
                "action" => "Updated Payment Type to: " . $request->payment_type,
                "actionUserUid" => Auth::user()->id,
                "actionUserDisplayName" => Auth::user()->userFirstName,
                "actionUserRole" => Auth::user()->userRole,
                "year" => $this_year,
            ]);
        } elseif ($request->type == "proofRegistration") {
            $newData = [
                'institutionStudy|Institution of Study' => $request->institStudy,
                'faculty|Faculty' => $request->faculty,
                'yearOfStudy|Year of Study' => $request->yearOfStudy,
            ];

            $updateData = [
                'institutionStudy' => $request->institStudy,
                'faculty' => $request->faculty,
                'yearOfStudy' => $request->yearOfStudy,
            ];
        } elseif ($request->type == "bursaryApproval") {
            $newData = [
                'studentType|Student Type' => $request->studentType,
                'burCompanyName|Burser Company Name' => $request->burCompanyName,
                'burRegNo|Burser Registration Number' => $request->burRegNo,
                'burContactPerson|Burser Contact Person' => $request->burContactPerson,
                'burContactNo|Burser Contact Number' => $request->burContactNo,
                'bContactNumber|Bursar Country Code' => $request->bContactNumber,
                'burEmail|Burser Email' => $request->burEmail,
                'nsfas_bursar|NSFAS Bursar' => $request->nsfas_bursar,
                'bAddress1|Bursar Street No' => $request->bAddress1,
                'bAddress2|Bursar Suburb' => $request->bAddress2,
                'bAddressCity|Bursar City' => $request->bAddressCity,
                'bAddressPostal|Bursar Postal' => $request->bAddressPostal,
                'bPayment|Payment Method' => $request->bPayment,
                'bint|Intermediary' => $request->bint,
                'bIntName|Intermediary Name' => $request->bIntName,
            ];

            $updateData = [
                'studentType' => $request->studentType,
                'burCompanyName' => $request->burCompanyName,
                'burRegNo' => $request->burRegNo,
                'burContactPerson' => $request->burContactPerson,
                'burContactNo' => $request->burContactNo,
                'burContactCode' => $request->burContactCode,
                'burEmail' => $request->burEmail,
                'nsfas_bursar' => $request->nsfas_bursar,
                'bAddress1' => $request->bAddress1,
                'bAddress2' => $request->bAddress2,
                'bAddressCity' => $request->bAddressCity,
                'bAddressPostal' => $request->bAddressPostal,
                'bPayment' => $request->bPayment,
                'bint' => $request->bint,
                'bIntName' => $request->bIntName,
            ];

            if ($oldStudentData->studentType !== $request->studentType) {
                $studentTypeChanged = 1;
            }

            if ($oldStudentData->kinFirstName !== null && $oldStudentData->kinFirstName !== "") {
                $updateData['rob_35_info'] = 1;
            }


            if (($request->studentType == 'Bursary' && $request->nsfas_bursar == '1' && $oldStudentData->nsfas_bursar !== '1') || ($studentTypeChanged == '1' && $request->studentType == 'NSFAS')) {

                // $booking = Booking::where('id', $oldStudentData->bookingId)->first();
                // // $ts1 = strtotime($booking->lease_from_date);
                // // $ts2 = strtotime($booking->lease_to_date);
                // // $month1 = date('m', $ts1);
                // // $month2 = date('m', $ts2);
                // // $diff = $month2 - $month1;
                // $diff = 0;
                // for($i = new DateTime($booking->lease_from_date); $i <= new DateTime($booking->lease_to_date); $i->modify('+1 month')){
                //     $diff++;
                // }



                // $institution = Lookups::where('id', $oldStudentData->institutionStudy)->first();
                // $funded = floatval($institution->nsfas_amount) * floatval($diff);
                // $thisBookingPayment = BookingPayment::where('bookingId', $oldStudentData->bookingId)->first();
                // BookingPayment::where('bookingId', $oldStudentData->bookingId)->update([
                //     'deposit' => '0',
                //     'loan_admin_fee' => '0',
                //     'total_funded' => $funded,
                //     'total_top_up' => floatval($thisBookingPayment->monthly_rental_total) - floatval($funded),
                //     'funded_monthly' => $institution->nsfas_amount,
                // ]);
                $studentTypeChanged = 1;
            }

            if (($request->studentType == 'Bursary' && $request->nsfas_bursar == '0' && $oldStudentData->nsfas_bursar !== '0') || ($studentTypeChanged == '1' && $request->studentType == 'Cash / Direct')) {

                // $booking = Booking::where('id', $oldStudentData->bookingId)->first();
                // // $ts1 = strtotime($booking->lease_from_date);
                // // $ts2 = strtotime($booking->lease_to_date);
                // // $month1 = date('m', $ts1);
                // // $month2 = date('m', $ts2);
                // // $diff = $month2 - $month1;
                // $diff = 0;
                // for($i = new DateTime($booking->lease_from_date); $i <= new DateTime($booking->lease_to_date); $i->modify('+1 month')){
                //     $diff++;
                // }

                // $institution = Lookups::where('id', $oldStudentData->institutionStudy)->first();
                // $admin_fee = Lookups::where('group_id', '8')->first();
                // $funded = floatval($institution->nsfas_amount) * floatval($diff);
                // $thisBookingPayment = BookingPayment::where('bookingId', $oldStudentData->bookingId)->first();
                // BookingPayment::where('bookingId', $oldStudentData->bookingId)->update([
                //     'deposit' => $thisBookingPayment->monthly_rental,
                //     'loan_admin_fee' => $admin_fee->lookup_name,
                //     'total_funded' => $thisBookingPayment->monthly_rental_total,
                //     'total_top_up' => '0',
                //     'funded_monthly' => $thisBookingPayment->monthly_rental,
                // ]);
                $studentTypeChanged = 1;
            }
        } elseif ($request->type == "bankStatement") {
            $newData = [
                'studentType|Student Type' => $request->studentType,
                'sponFirstName|Parent / Sponser First Name' => $request->sponFirstName,
                'sponLastName| Parent / Sponser Last Name' => $request->sponLastName,
                'pNationality| Sponsor / Parent Nationality' => $request->pNationality,
                'sponId| Sponsor / Parent I.D Number' => $request->sponId,
                'pPassportNo| Sponsor / Parent Passport' => $request->pPassportNo,
                'sponEmail| Sponsor Email Address' => $request->sponEmail,
                'sponCell| Sponsor Cellphone Number' => $request->sponCellNo,
                'sponCellCode| Sponsor Country Code' => $request->sponCellCode,
                'pAddress1|Sponsor Street No' => $request->pAddress1,
                'pAddress2|Sponsor Suburb' => $request->pAddress2,
                'pAddressCity|Sponsor City' => $request->pAddressCity,
                'pAddressPostal|Sponsor Postal' => $request->pAddressPostal
            ];

            $updateData = [
                'studentType' => $request->studentType,
                'sponFirstName' => $request->sponFirstName,
                'sponLastName' => $request->sponLastName,
                'pNationality' => $request->pNationality,
                'sponId' => $request->sponId,
                'pPassportNo' => $request->pPassportNo,
                'sponEmail' => $request->sponEmail,
                'sponCell' => $request->sponCellNo,
                'sponCellCode' => $request->sponCellCode,
                'pAddress1' => $request->pAddress1,
                'pAddress2' => $request->pAddress2,
                'pAddressCity' => $request->pAddressCity,
                'pAddressPostal' => $request->pAddressPostal,
            ];

            if ($oldStudentData->studentType !== $request->studentType) {
                $studentTypeChanged = 1;
            }

            if ($oldStudentData->kinFirstName !== null && $oldStudentData->kinFirstName !== "") {
                $updateData['rob_35_info'] = 1;
            }


            if (($request->studentType == 'Bursary' && $request->nsfas_bursar == '1' && $oldStudentData->nsfas_bursar !== '1') || ($studentTypeChanged == '1' && $request->studentType == 'NSFAS')) {

                // $booking = Booking::where('id', $oldStudentData->bookingId)->first();
                // // $ts1 = strtotime($booking->lease_from_date);
                // // $ts2 = strtotime($booking->lease_to_date);
                // // $month1 = date('m', $ts1);
                // // $month2 = date('m', $ts2);
                // // $diff = $month2 - $month1;
                // $diff = 0;
                // for($i = new DateTime($booking->lease_from_date); $i <= new DateTime($booking->lease_to_date); $i->modify('+1 month')){
                //     $diff++;
                // }

                // $institution = Lookups::where('id', $oldStudentData->institutionStudy)->first();
                // $funded = floatval($institution->nsfas_amount) * floatval($diff);
                // $thisBookingPayment = BookingPayment::where('bookingId', $oldStudentData->bookingId)->first();
                // BookingPayment::where('bookingId', $oldStudentData->bookingId)->update([
                //     'deposit' => '0',
                //     'loan_admin_fee' => '0',
                //     'total_funded' => $funded,
                //     'total_top_up' => floatval($thisBookingPayment->monthly_rental_total) - floatval($funded),
                //     'funded_monthly' => $institution->nsfas_amount,
                // ]);
                $studentTypeChanged = 1;
            }

            if (($request->studentType == 'Bursary' && $request->nsfas_bursar == '0' && $oldStudentData->nsfas_bursar !== '0') || ($studentTypeChanged == '1' && $request->studentType == 'Cash / Direct')) {

                // $booking = Booking::where('id', $oldStudentData->bookingId)->first();
                // // $ts1 = strtotime($booking->lease_from_date);
                // // $ts2 = strtotime($booking->lease_to_date);
                // // $month1 = date('m', $ts1);
                // // $month2 = date('m', $ts2);
                // // $diff = $month2 - $month1;
                // $diff = 0;
                // for($i = new DateTime($booking->lease_from_date); $i <= new DateTime($booking->lease_to_date); $i->modify('+1 month')){
                //     $diff++;
                // }

                // $institution = Lookups::where('id', $oldStudentData->institutionStudy)->first();
                // $admin_fee = Lookups::where('group_id', '8')->first();
                // $funded = floatval($institution->nsfas_amount) * floatval($diff);
                // $thisBookingPayment = BookingPayment::where('bookingId', $oldStudentData->bookingId)->first();
                // BookingPayment::where('bookingId', $oldStudentData->bookingId)->update([
                //     'deposit' => $thisBookingPayment->monthly_rental,
                //     'loan_admin_fee' => $admin_fee->lookup_name,
                //     'total_funded' => $thisBookingPayment->monthly_rental_total,
                //     'total_top_up' => '0',
                //     'funded_monthly' => $institution->monthly_rental,
                // ]);
                $studentTypeChanged = 1;
            }
        }

        //$newData = ['userTitle|Title' => $request->title,'userCell|Cellphone Number' => $request->cell_no,'userEmail|Email' => $request->email,'year|Year' => "2022",'sponCell|Parent / Sponser Cellphone Number' => $request->pCell_no,'sponEmail|Parent / Sponser Email' => $request->pEmail,'kinFirstName|Next of Kin First Name' => $request->kFirstName,'kinLastName|Next of Kin Last Name' => $request->kLastName,'kinTitle|Next of Kin Title' => $request->kTitle,'kinId|Next of Kin I.D Number' => $request->kIdNumber,'kinAddressStr|Next of Kin Street Number' => $request->kAddress1,'kinAddressSuburb|Next of Kin Suburb' => $request->kAddress2,'kinAddressCity|Next of Kin City' => $request->kAddressCity,'kinAddressPost|Next of Kin Postal Code' => $request->kAddressPostal,'kinRelationship|Next of Kin Relationship' => $request->kRelationship,'kinTelNo|Next of Kin Telephone Number' => $request->kTeleNo,'kinCellNo|Next of Kin Cellphone Number' => $request->kCellNo,'kinWorkNo|Next of Kin Work Number' => $request->kWorkNo,'kinEmail|Next of Kin Email' => $request->kEmail,'kinNationality|Next of Kin Nationality' => $request->kinNationality,'kinPassportNo|Next of Kin Passport Number' => $request->kinPassportNo,'pAddress1|Parent / Sponser Street Number' => $request->pAddress1,'pAddress2|Parent / Sponser Suburb' => $request->pAddress2,'pAddressCity|Parent / Sponser City' => $request->pAddressCity,'pAddressPostal|Parent / Sponser Postal Code' => $request->pAddressPostal,'userAddress1|Street Number' => $request->userAddress1,'userAddress2|Suburb' => $request->userAddress2,'userAddressCity|City' => $request->userAddressCity,'userAddressPostal|PostalCode' => $request->userAddressPostal, 'bAddress1|Burser Street Number' => $request->bAddress1,'bAddress2|Burser Suburb' => $request->bAddress2,'bAddressCity|Burser City' => $request->bAddressCity,'bAddressPostal|Burser Postal Code' => $request->bAddressPostal,'bPayment|Burser Payment' => $request->bPayment,'bint|Burser Intermediary' => $request->bint,'bIntName|Burser Intermediary Name' => $request->bIntName,];



        if (isset($newData)) {
            foreach ($newData as $key => $new) {

                $info = explode("|", $key);
                $key = $info[0];
                $changedField = $info[1];

                if ($changedField == "NSFAS Bursar") {

                    if ($oldStudentData->$key !== 1) {
                        $oldStudentData->$key = "No";
                    } else {
                        $oldStudentData->$key = "Yes";
                    }

                    if ($new == 1) {
                        $new = "Yes";
                    } else {
                        $new = "No";
                    }
                }

                if ($changedField == "Gender") {
                    if ($oldStudentData->$key == 1) {
                        $oldStudentData->$key = "Male";
                    } elseif ($oldStudentData->$key == 2) {
                        $oldStudentData->$key = "Female";
                    }

                    if ($new == 1) {
                        $new = "Male";
                    } elseif ($new == 2) {
                        $new = "Female";
                    }
                }


                if ($oldStudentData->$key !== $new) {
                    ActionList::create([
                        "userUid" => $request->userUid,
                        "action" => "Updated " . $changedField . " From " . $oldStudentData->$key . " to " . $new,
                        "actionUserUid" => Auth::user()->id,
                        "actionUserDisplayName" => Auth::user()->userFirstName,
                        "actionUserRole" => Auth::user()->userRole,
                        "year" => $this_year,
                    ]);
                }
            }

            //$updateData

            // User::where('id', $request->userUid)->update($updateData);
            StudentsInfo::where('userUid', $request->userUid)->where('year', $this_year)->update($updateData);
        }

        // User::where('id', $request->userUid)->update([

        // 'kinNationality' => $request->kinNationality,
        //     'kinPassportNo' => $request->kinPassportNo,
        //     'userTitle' => $request->title,            
        //     'userCell' => $request->cell_no,
        //     'userEmail' => $request->email,

        //     // 'institutionCampus' => $request->institCampus,
        //     'year' => "2022",

        //     'sponCell' => $request->pCell_no,
        //     'sponEmail' => $request->pEmail,



        //     'kinFirstName' => $request->kFirstName,
        //     'kinLastName' => $request->kLastName,
        //     'kinTitle' => $request->kTitle,
        //     'kinId' => $request->kIdNumber,
        //     'kinAddressStr' => $request->kAddress1,
        //     'kinAddressSuburb' => $request->kAddress2,
        //     'kinAddressCity' => $request->kAddressCity,
        //     'kinAddressPost' => $request->kAddressPostal,
        //     'kinRelationship' => $request->kRelationship,
        //     'kinTelNo' => $request->kTeleNo,
        //     'kinCellNo' => $request->kCellNo,
        //     'kinWorkNo' => $request->kWorkNo,
        //     'kinEmail' => $request->kEmail,

        //     'pAddress1' => $request->pAddress1,
        //     'pAddress2' => $request->pAddress2,
        //     'pAddressCity' => $request->pAddressCity,
        //     'pAddressPostal' => $request->pAddressPostal,
        //     'userAddress1' => $request->userAddress1,
        //     'userAddress2' => $request->userAddress2,
        //     'userAddressCity' => $request->userAddressCity,
        //     'userAddressPostal' => $request->userAddressPostal,
        //     'app_address' => $request->app_address,
        //     'app_address_p' => $request->app_address_p,
        //     'app_parent_kin' => $request->app_parent_kin,
        //     'bAddress1' => $request->bAddress1,
        //     'bAddress2' => $request->bAddress2,
        //     'bAddressCity' => $request->bAddressCity,
        //     'bAddressPostal' => $request->bAddressPostal,
        //     'bPayment' => $request->bPayment,
        //     'bint' => $request->bint,
        //     'bIntName' => $request->bIntName,
        //     // 'nsfas_bursar' => $request->nsfas_bursar,
        // ]);

        if ($request->type == "bursaryApproval" || $request->type == "bankStatement") {
            app('App\Http\Controllers\HomeController')->paymentDeatilsInternal($request->userUid);
        }

        return ["done", $studentTypeChanged];
    }

    public function adminFileUpload(Request $request)
    {
        $userUid = $request->userUid;
        $fileType = $request->fileType;

        if ((int) Auth::user()->userRole === 0 && (int) Auth::id() !== (int) $userUid) {
            abort(403, 'You are not authorised to upload documents for this student.');
        }

        $this_year = Lookups::resolveYearForUser((int) $userUid, Session::get('year'));

        if (MonthlyPopDocument::isMonthlyPop($fileType)) {
            $monthlyPopRequest = UserFiles::where('userUid', $userUid)
                ->where('fileId', $fileType)
                ->where('year', $this_year)
                ->first();

            if (!$monthlyPopRequest) {
                return response()->json(['message' => 'This Monthly POP upload has not been requested.'], 422);
            }
        }

        $fileUrlBack = "";

        if ($request->hasFile('file')) {

            if ($request->file('file')->isValid()) {

                $filenameWithExt  = $request->file('file')->getClientOriginalName();
                $fileName = pathinfo($filenameWithExt, PATHINFO_FILENAME);
                $extension = $request->file('file')->extension();
                $fileNameToStore = $fileName . '_' . time() . '.' . $extension;

                $request->file('file')->storeAs('public/files/' . $userUid . '/', $fileNameToStore);

                $fileUrl = 'files/' . $userUid . '/' . $fileNameToStore;
                $fileUrlBack = $fileUrl;

                $hasFile = UserFiles::where('userUid', $userUid)->where('fileId', $fileType)->where('year', $this_year)->first();

                $user_status = $this->get_user_status($fileType, "", StudentsInfo::where('userUid', $userUid)->where('year', $this_year)->first());
                $field_data = $user_status['field_data'];
                $field_doc = $user_status['field_doc'];

                if (Auth::user()->userFirstName == null) {
                    $name = StudentsInfo::where('userUid', $userUid)->where('year', $this_year)->pluck('userFirstName')->first();
                } else {
                    $name = Auth::user()->userFirstName;
                }

                if (!$hasFile) {
                    UserFiles::create([
                        'fileId' => $fileType,
                        'userUid' => $userUid,
                        'fileName' => $fileNameToStore,
                        'fileUrl' => $fileUrl,
                        'status' => "Uploaded",
                        'uploaded_by' => $name,
                        'year' => $this_year,
                    ]);

                    $text = "Uploaded " . $user_status['typeName'] . " for review";
                } else {
                    UserFiles::where('userUid', $userUid)->where('fileId', $fileType)->where('year', $this_year)->update([
                        'fileId' => $fileType,
                        'userUid' => $userUid,
                        'fileName' => $fileNameToStore,
                        'fileUrl' => $fileUrl,
                        'status' => "Uploaded",
                        'uploaded_by' => $name,
                        'year' => $this_year,
                    ]);
                    $text = "Re-uploaded " . $user_status['typeName'] . " for review";
                }

                // $cur_status = User::find($userUid);
                $cur_status = StudentsInfo::where('userUid', $userUid)->where('year', $this_year)->first();

                //Update data status back to pending
                if (!empty($field_data)) {
                    //If the data was already approved then unapprove
                    if ($cur_status->{$field_data} == 1) {
                        // User::where('id', $userUid)->update([$field_data => '0']);        
                        StudentsInfo::where('userUid', $userUid)->where('year', $this_year)->update([$field_data => '0']);
                    }
                }

                //Update Robot status back to pending
                if (!empty($field_doc)) {
                    // User::where('id', $userUid)->update([$field_doc => '1']);
                    $pendingStatus = $field_doc === 'rob_65_debt' ? '2' : '1';
                    StudentsInfo::where('userUid', $userUid)->where('year', $this_year)->update([$field_doc => $pendingStatus]);
                }

                //Get the file
                $file = UserFiles::where('userUid', $userUid)->where('fileId', $fileType)->where('year', $this_year)->first();

                if (Auth::user()->userFirstName == null) {
                    $name = StudentsInfo::where('userUid', $userUid)->where('year', $this_year)->pluck('userFirstName')->first();
                } else {
                    $name = Auth::user()->userFirstName;
                }

                $actionData = [
                    "userUid" => $userUid,
                    "action" => $text,
                    "actionUserUid" => Auth::user()->id,
                    "actionUserDisplayName" => $name,
                    "actionUserRole" => Auth::user()->userRole,
                    "year" => $this_year,
                ];

                if (MonthlyPopDocument::isMonthlyPop($fileType)) {
                    $period = MonthlyPopDocument::period($fileType);
                    $bookingId = Booking::where('userId', $userUid)
                        ->where('year', $this_year)
                        ->value('id');
                    $actionData['meta'] = [
                        'type' => 'monthly_pop',
                        'user_file_id' => $file->id,
                        'period' => $period,
                        'due_date' => $period ? $period . '-01' : null,
                        'amount' => $bookingId
                            ? BookingPayment::where('bookingId', $bookingId)->value('monthly_pop_amount')
                            : null,
                    ];
                }

                ActionList::create($actionData);

                $this->update_user_status($userUid);

                // If the applicant just submitted booking payment proof (Step 5), auto-request Debt Assurity for Cash students.
                if ($fileType === 'proof_of_payment' && Auth::user()->userRole == 0) {
                    $this->assurityService->maybeAutoRequestAfterStep5($userUid, $this_year, [
                        'user_uid' => Auth::user()->id,
                        'display_name' => $name,
                        'role' => 0,
                    ], 'step5-manual-pop');
                }

                return [$file->id, UserFiles::where('userUid', $userUid)->where('year', $this_year)->first(), $file];
            } else {
                return ["error", "File Not Valid"];
            }
        } else {
            return ["error", "No File Detected"];
        }
    }

    public function update_user_status($user_id)
    {
        $this_year = Lookups::resolveYearForUser((int) $user_id, Session::get('year'));

        $user = User::with('files')->where('id', $user_id)->first();
        $userInfo = StudentsInfo::where('userUid', $user_id)->where('year', $this_year)->first();
        $userFiles = UserFiles::where('userUid',  $user_id)->where('year', $this_year)->get();
        if (!$userInfo) {
            return;
        }

        if ($userInfo->overall_status !== "Cancelled" && $userInfo->overall_status !== "Rejected" && $userInfo->applicationStatus !== "Approved Confirmed") {

            $booking = "Rejected";
            $files_for_booking = [];

            //files for booking status === Proof of payment - ID Copy
            foreach ($userFiles as $file) {
                if ($file->fileId == "proof_of_payment" || $file->fileId == "copyID") {
                    array_push($files_for_booking, $file->status);
                }
            }

            //Default application files that all students have
            $file_types = ["studentCard", "proofRegistration"];

            //Add in additional files based on student type.
            if ($userInfo->studentType == "Cash / Direct") {
                array_push($file_types, "bankStatement");
            } elseif ($userInfo->studentType == "NSFAS" || $userInfo->studentType == "Bursary") {
                array_push($file_types, "bursaryApproval");
            }

            $application = "Rejected";
            $files_for_application = [];

            //files for application status
            foreach ($userFiles as $file) {
                if (in_array($file->fileId, $file_types)) {
                    array_push($files_for_application, $file->status);
                }
            }

            //lease
            $lease = "na";

            foreach ($userFiles as $file) {
                if ($file->fileId == "moveIn") {
                    if ($file->status == "Approved") {
                        $lease = "Approved";
                    } else if ($file->status == "Uploaded") {
                        $lease = "Action";
                    } else {
                        $lease = "Rejected";
                    }
                }
            }

            //Check all status in booking to get final booking status
            if (count($files_for_booking) == "2" && in_array("Approved", $files_for_booking)) {
                $booking = "Approved";
            }
            if (in_array("Rejected", $files_for_booking)) {
                $booking = "Rejected";
            }
            if (in_array("Uploaded", $files_for_booking)) {
                $booking = "Action";
            }
            if ($lease !== "na") {
                $booking = "Approved Confirmed";
            }

            //Check all status in application to get final booking status
            if (count($files_for_application) == "3" && in_array("Approved", $files_for_application)) {
                $application = "Approved";
            }
            if (in_array("Rejected", $files_for_application)) {
                $application = "Rejected";
            }
            if (in_array("Uploaded", $files_for_application)) {
                $application = "Action";
            }
            if ($lease !== "na") {
                $application = "Approved Confirmed";
            }

            //overall status
            $overall = "Incomplete";

            if ($booking == "Action" || $application == "Action" || $lease == "Action") {
                $overall = "Pending";
            }

            if ($booking == "Approved" && $application == "Approved") {
                $overall = "Pending";
            }

            if ($booking == "Approved Confirmed" && $application == "Approved Confirmed" && $lease == "Approved") {
                $overall = "Approved";
            }

            // User::where('id', $user_id)->update(['bookingStatus' => $booking, 'applicationStatus' => $application, 'overall_status' => $overall]);
            StudentsInfo::where('useruid', $user_id)->where('year', $this_year)->update(['bookingStatus' => $booking, 'applicationStatus' => $application, 'overall_status' => $overall]);
        }

        if ($userInfo->applicationStatus == "Approved Confirmed") {
            //lease
            $lease = "na";

            foreach ($userFiles as $file) {
                if ($file->fileId == "moveIn") {
                    if ($file->status == "Approved") {
                        $lease = "Approved";
                    } else if ($file->status == "Uploaded") {
                        $lease = "Action";
                    } else {
                        $lease = "Rejected";
                    }
                }
            }

            if ($lease == "na" || $lease == "Rejected") {
                $overall = "Incomplete";
            }

            if ($lease == "Action") {
                $overall = "Pending";
            }

            if ($lease == "Approved") {
                $overall = "Approved";
            }

            // User::where('id', $user_id)->update(['overall_status' => $overall]);
            StudentsInfo::where('useruid', $user_id)->where('year', $this_year)->update(['overall_status' => $overall]);
        }
    }

    public function add_other_document(Request $request)
    {
        $userUid = $request->userId;
        $documentNewName = $request->docName;

        $this_year = Lookups::resolveYearForUser((int) $userUid, Session::get('year'));

        UserFiles::create([
            'fileId' => 'other_' . str_replace(" ", "_", $documentNewName),
            'userUid' => $userUid,
            'year' => $this_year,
        ]);

        $studentInfo  = StudentsInfo::where('useruid', $userUid)->where('year', $this_year)->first();

        $payment = BookingPayment::where('bookingId', $studentInfo->bookingId)->first();


        // User::where('id', $userUid)->update(['rob_45_other' => '0']);
        if (($payment->rob_b_waived == '0' || $payment->rob_b_waived == '2') && ($payment->rob_loan_waived == '0' || $payment->rob_loan_waived == '2') && ($payment->rob_deposit_waived == '0' || $payment->rob_deposit_waived == '2')) {
            StudentsInfo::where('userUid', $userUid)->where('year', $this_year)->update(['rob_45_other' => '0']);
        } else {
            StudentsInfo::where('userUid', $userUid)->where('year', $this_year)->update(['rob_45_other' => '1']);
        }

        return 'other_' . str_replace(" ", "_", $documentNewName);
    }

    public function remove_document_upload(Request $request)
    {
        $userUid = $request->userId;
        $fileName = $request->fileName;

        $this_year = Lookups::resolveYearForUser((int) $userUid, Session::get('year'));

        UserFiles::where('fileId', $fileName)->where('userUid', $userUid)->where('year', $this_year)->delete();

        ActionList::create([
            "userUid" => $userUid,
            "action" => "Deleted " . strtoupper(str_replace("_", " ", $fileName)),
            "actionUserUid" => Auth::user()->id,
            "actionUserDisplayName" => Auth::user()->userFirstName,
            "actionUserRole" => Auth::user()->userRole,
            "year" => $this_year,
        ]);

        $allOtherFiles = UserFiles::where('userUid', $userUid)
            ->where('year', $this_year)
            ->whereNotIn('fileId', [
                'proof_of_payment',
                'copyID',
                'studentCard',
                'proofRegistration',
                'bursaryApproval',
                'bankStatement',
                'moveIn',
                'tempMoveIn',
                'quote',
                'invoice',
            ])
            ->get();

        if (count($allOtherFiles) == 0) {
            // User::where('id', $userUid)->update(['rob_45_other' => '3']);
            // StudentsInfo::where('userUid', $userUid)->where('year', $this_year)->update(['rob_45_other' => '3']);

            $studentInfo  = StudentsInfo::where('useruid', $userUid)->where('year', $this_year)->first();
            $payment = BookingPayment::where('bookingId', $studentInfo->bookingId)->first();

            if ($payment->rob_b_waived == '0' && $payment->rob_loan_waived == '0' && $payment->rob_deposit_waived == '0') {
                StudentsInfo::where('userUid', $userUid)->where('year', $this_year)->update(['rob_45_other' => '3']);
            } elseif ($payment->rob_b_waived == '1' || $payment->rob_loan_waived == '1' || $payment->rob_deposit_waived == '1') {
                StudentsInfo::where('userUid', $userUid)->where('year', $this_year)->update(['rob_45_other' => '1']);
            } else {
                StudentsInfo::where('userUid', $userUid)->where('year', $this_year)->update(['rob_45_other' => '2']);
            }
        } else {
            $highest = 2;

            foreach ($allOtherFiles as $otherFile) {
                if ($otherFile->status == "Approved") {
                    $value = 2;
                } else if ($otherFile->status == "Uploaded") {
                    $value = 1;
                } else {
                    $value = 0;
                }

                if ($value < $highest) {
                    $highest = $value;
                }
            }

            $studentInfo  = StudentsInfo::where('useruid', $userUid)->where('year', $this_year)->first();
            $payment = BookingPayment::where('bookingId', $studentInfo->bookingId)->first();

            // User::where('id', $userUid)->update(['rob_45_other' => $highest]);

            if ($payment->rob_b_waived == '1' || $payment->rob_loan_waived == '1' || $payment->rob_deposit_waived == '1') {
                StudentsInfo::where('userUid', $userUid)->where('year', $this_year)->update(['rob_45_other' => '1']);
            } else {
                StudentsInfo::where('userUid', $userUid)->where('year', $this_year)->update(['rob_45_other' => $highest]);
            }
        }
    }
}
