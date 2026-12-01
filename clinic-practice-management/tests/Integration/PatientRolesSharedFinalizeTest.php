				<?php

																		declare(strict_types=1);

																														namespace ClinicCore\Tests\Integration;

																																			use ClinicCore\Application\Scope\ScopeContext;
																															use ClinicCore\Auth\RolesAndCapabilities;
																						use ClinicCore\Bootstrap\App;
															use WP_REST_Request;
																use WP_REST_Response;
															use WP_UnitTestCase;

																																														/** Role cells for the shared prescription-finalize route. */
																																																		final class PatientRolesSharedFinalizeTest extends WP_UnitTestCase
	{
																								private int $clinicId = 0;
																									private int $patientId = 0;
																								private int $doctorId = 0;
																							private int $visitId = 0;
																												private int $prescriptionId = 0;
																												private int $organizationId = 0;
																									private int $locationId = 0;
																				/** @var list<int> */
																								private array $users = [];

																												protected function setUp(): void
					{
																				parent::setUp();
																														App::migrations()->migrate();
																						App::resetScope();
																									ScopeContext::clear();
																																	RolesAndCapabilities::register();
																		global $wpdb;
																															$now = App::db()->nowUtcSql();
																																$tag = bin2hex(random_bytes(5));
																																																$wpdb->insert($wpdb->prefix . 'cpms_organizations', [
																																																																																	'name' => 'Patient roles ' . $tag, 'slug' => 'patient-roles-' . $tag, 'status' => 'active',
																																													'created_at' => $now, 'updated_at' => $now,
											]);
																																												$this->organizationId = (int) $wpdb->insert_id;
																																												$wpdb->insert($wpdb->prefix . 'cpms_clinics', [
																																																																																																'organization_id' => $this->organizationId, 'name' => 'Patient roles', 'slug' => 'patient-roles-clinic-' . $tag,
																																																												'timezone' => 'UTC', 'created_at' => $now, 'updated_at' => $now,
											]);
																																							$this->clinicId = (int) $wpdb->insert_id;
																																													$wpdb->insert($wpdb->prefix . 'cpms_locations', [
																																																																														'clinic_id' => $this->clinicId, 'name' => 'Main', 'slug' => 'patient-roles-loc-' . $tag,
																																																																																								'timezone' => 'UTC', 'is_primary' => 1, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now,
											]);
																																									$this->locationId = (int) $wpdb->insert_id;
																																																															$this->doctorId = $this->userWithRole(RolesAndCapabilities::ROLE_DOCTOR);
																																																																																												$membershipId = cpms_test_seed_membership($this->doctorId, $this->clinicId, RolesAndCapabilities::ROLE_DOCTOR);
																																																																				self::assertGreaterThan(0, $membershipId, 'fixture: doctor membership exists');
																																														$wpdb->insert($wpdb->prefix . 'cpms_clinicians', [
																																																																																					'clinic_id' => $this->clinicId, 'wp_user_id' => $this->doctorId, 'full_name' => 'Fixture Doctor',
																																																										'is_active' => 1, 'created_at' => $now, 'updated_at' => $now,
											]);
																																					$clinicianId = (int) $wpdb->insert_id;
																																																																																									App::membership_service()->assign_clinician_locations($clinicianId, [$this->locationId], $this->locationId);
																																												$wpdb->insert($wpdb->prefix . 'cpms_patients', [
																																																																																		'clinic_id' => $this->clinicId, 'mrn' => 'PR-' . strtoupper($tag), 'first_name' => 'Fixture',
																																																																					'last_name' => 'Patient', 'mobile' => '0912' . random_int(1000000, 9999999),
																																																													'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
											]);
																																								$this->patientId = (int) $wpdb->insert_id;
																																											$wpdb->insert($wpdb->prefix . 'cpms_visits', [
																																																												'clinic_id' => $this->clinicId, 'clinician_id' => $clinicianId,
																																																						'patient_id' => $this->patientId, 'source' => 'walk_in',
																																																																													'status' => 'in_consultation', 'visit_date' => gmdate('Y-m-d'), 'check_in_at' => $now,
																																																																																		'consultation_started_at' => $now, 'active' => 1, 'created_at' => $now, 'updated_at' => $now,
											]);
																																						$this->visitId = (int) $wpdb->insert_id;
																																																$wpdb->insert($wpdb->prefix . 'cpms_prescriptions', [
																																																																											'clinic_id' => $this->clinicId, 'prescription_number' => 'PRX-' . strtoupper($tag),
																																																																																				'visit_id' => $this->visitId, 'patient_id' => $this->patientId, 'clinician_id' => $clinicianId,
																																																																																	'status' => 'draft', 'is_patient_visible' => 1, 'created_at' => $now, 'updated_at' => $now,
											]);
																																												$this->prescriptionId = (int) $wpdb->insert_id;
																																																																										self::assertGreaterThan(0, $this->prescriptionId, 'fixture: draft prescription exists');
					}

																															protected function tearDown(): void
					{
																		global $wpdb;
																												if ($this->clinicId > 0) {
																																																																												$wpdb->delete($wpdb->prefix . 'cpms_prescriptions', ['id' => $this->prescriptionId]);
																																																																		$wpdb->delete($wpdb->prefix . 'cpms_visits', ['id' => $this->visitId]);
																																																																					$wpdb->delete($wpdb->prefix . 'cpms_patients', ['id' => $this->patientId]);
																																																																											$wpdb->delete($wpdb->prefix . 'cpms_clinicians', ['clinic_id' => $this->clinicId]);
																																																																																	$wpdb->delete($wpdb->prefix . 'cpms_clinic_memberships', ['clinic_id' => $this->clinicId]);
																																																																						$wpdb->delete($wpdb->prefix . 'cpms_locations', ['id' => $this->locationId]);
																																																																			$wpdb->delete($wpdb->prefix . 'cpms_clinics', ['id' => $this->clinicId]);
																																																																												$wpdb->delete($wpdb->prefix . 'cpms_organizations', ['id' => $this->organizationId]);
									}
																										wp_set_current_user(0);
																						App::resetScope();
																									ScopeContext::clear();
																																			foreach ($this->users as $userId) {
																														wp_delete_user($userId);
									}
																							parent::tearDown();
					}

																																															public function testSharedFinalize_doctor_Allowed(): void
					{
																													$this->assertDraftExists();
																																												$response = $this->dispatchAs($this->doctorId);
																															$data = $response->get_data();
																																																																				self::assertSame(200, $response->get_status(), $this->statusMessage($response));
																																																																																									self::assertSame($this->prescriptionId, (int) ($data['data']['id'] ?? 0), $this->statusMessage($response));
					}

																																															public function testSharedFinalize_patient_Denied(): void
					{
																																																							$this->assertDeniedAsRole(RolesAndCapabilities::ROLE_PATIENT);
					}

																																																	public function testSharedFinalize_secretary_Denied(): void
					{
																																																								$this->assertDeniedAsRole(RolesAndCapabilities::ROLE_SECRETARY);
					}

																																																	public function testSharedFinalize_accountant_Denied(): void
					{
																																																									$this->assertDeniedAsRole(RolesAndCapabilities::ROLE_ACCOUNTANT);
					}

																																															public function testSharedFinalize_manager_Denied(): void
					{
																																																							$this->assertDeniedAsRole(RolesAndCapabilities::ROLE_MANAGER);
					}

																																																	public function testSharedFinalize_anonymous_Denied(): void
					{
																													$this->assertDraftExists();
																																	$response = $this->dispatchAs(0);
																																																																				self::assertSame(401, $response->get_status(), $this->statusMessage($response));
																																																																																																			self::assertSame('CLINIC_UNAUTHORIZED', (string) ($response->get_data()['code'] ?? ''), $this->statusMessage($response));
					}

																																														private function assertDeniedAsRole(string $role): void
					{
																													$this->assertDraftExists();
																																				$userId = $this->userWithRole($role);
																																						$response = $this->dispatchAs($userId);
																																																																				self::assertSame(403, $response->get_status(), $this->statusMessage($response));
																																																																																															self::assertSame('rest_forbidden', (string) ($response->get_data()['code'] ?? ''), $this->statusMessage($response));
					}

																																				private function assertDraftExists(): void
					{
																		global $wpdb;
																																				$row = $wpdb->get_row($wpdb->prepare(
																																																																																'SELECT id, clinic_id, status FROM ' . $wpdb->prefix . 'cpms_prescriptions WHERE id = %d',
																												$this->prescriptionId
																	), ARRAY_A);
																																																																										self::assertNotEmpty($row, 'fixture: target prescription exists before route request');
																																																					self::assertSame($this->clinicId, (int) $row['clinic_id']);
																																															self::assertSame('draft', (string) $row['status']);
					}

																																																private function dispatchAs(int $userId): WP_REST_Response
					{
																						App::resetScope();
																									ScopeContext::clear();
																														wp_set_current_user($userId);
																																																																																								$request = new WP_REST_Request('POST', '/clinic/v1/prescriptions/' . $this->prescriptionId . '/finalize');
																																																								$request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
																																																											$request->set_header('X-CPMS-Clinic-Id', (string) $this->clinicId);
																																																														$request->set_header('X-CPMS-Location-Id', (string) $this->locationId);
																																	return rest_do_request($request);
					}

																																																						private function statusMessage(WP_REST_Response $response): string
					{
																															$data = $response->get_data();
																																																																							return sprintf('route=/prescriptions/{id}/finalize actual_status=%d actual_code=%s',
																																																																														$response->get_status(), is_array($data) ? (string) ($data['code'] ?? 'none') : 'none');
					}

																																								private function userWithRole(string $role): int
					{
																																																																			$name = 'patient_roles_' . strtolower($role) . '_' . bin2hex(random_bytes(4));
																																																																								$id = (int) wp_create_user($name, wp_generate_password(22), $name . '@test.invalid');
																																self::assertGreaterThan(0, $id);
																																			get_userdata($id)->set_role($role);
																								$this->users[] = $id;
																	return $id;
					}
	}
